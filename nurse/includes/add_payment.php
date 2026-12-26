<?php
// شاشة "إضافة دفعة": يضمّها patient_balance.php?action=add_payment بعد معالجة الحفظ
if (!isset($pdo, $today, $payment_methods)) {
    http_response_code(404);
    exit;
}

// القيم المرسلة تبقى في النموذج عند الخطأ
$posted = fn($key, $default = '') => is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;

$patient_id = (int)$posted('patient_id', (string)($_GET['patient_id'] ?? 0));
$stmt = $pdo->prepare("SELECT id, name, phone FROM patients WHERE id = ? AND status = 'active'");
$stmt->execute([$patient_id]);
$patient = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

$money = fn($v) => number_format((float)$v, 0);
$treatments = $recent = $patients = $debtors = [];
$selected = 0;

$patients = $pdo->query("SELECT id, name, phone FROM patients WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

if ($patient) {
    $stmt = $pdo->prepare("
        SELECT t.id, t.treatment_date, t.cost, COALESCE(tt.name_ar, t.treatment_type) AS type_name, t.treatment_details
        FROM treatments t
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE t.patient_id = ?
        ORDER BY t.treatment_date DESC, t.id DESC
    ");
    $stmt->execute([$patient['id']]);
    $paid = treatmentPaidAmounts($patient['id']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $t['cost'] = (float)$t['cost'];
        $t['paid'] = (float)($paid[$t['id']] ?? 0);
        $t['left'] = max(0, round($t['cost'] - $t['paid'], 2));
        $t['settled'] = $t['cost'] > 0 && $t['left'] <= 0;
        $treatments[$t['id']] = $t;
    }
    // غير المسدَّدة أولاً
    uasort($treatments, fn($a, $b) => $a['settled'] <=> $b['settled']);

    // العلاج المحدد: المُرسل أو الذي في الرابط، ثم الوحيد غير المسدَّد، ثم الوحيد
    $wanted = (int)$posted('treatment_id', (string)($_GET['treatment_id'] ?? 0));
    $unpaid = array_filter($treatments, fn($t) => $t['left'] > 0);
    if (isset($treatments[$wanted])) {
        $selected = $wanted;
    } elseif (count($unpaid) === 1) {
        $selected = array_key_first($unpaid);
    } elseif (count($treatments) === 1) {
        $selected = array_key_first($treatments);
    }

    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE patient_id = ?");
    $stmt->execute([$patient['id']]);
    $total_paid = (float)$stmt->fetchColumn();
    $total_cost = array_sum(array_column($treatments, 'cost'));
    $balance = round($total_cost - $total_paid, 2);

    $stmt = $pdo->prepare("SELECT amount, payment_method, payment_date FROM payments WHERE patient_id = ? ORDER BY payment_date DESC, id DESC LIMIT 5");
    $stmt->execute([$patient['id']]);
    $recent = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    // اختصار: المرضى الذين عليهم أكبر المبالغ
    $debtors = $pdo->query("
        SELECT p.id, p.name, p.phone, c.total - COALESCE(x.total, 0) AS balance
        FROM patients p
        JOIN (SELECT patient_id, SUM(cost) AS total FROM treatments WHERE cost IS NOT NULL GROUP BY patient_id) c ON c.patient_id = p.id
        LEFT JOIN (SELECT patient_id, SUM(amount) AS total FROM payments GROUP BY patient_id) x ON x.patient_id = p.id
        WHERE p.status = 'active' AND c.total > COALESCE(x.total, 0)
        ORDER BY balance DESC
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);
}

$method = $posted('payment_method', 'cash');
$payment_date = $posted('payment_date', $today);
$receipt = $posted('receipt_number');
$notes = $posted('notes');
$method_icons = ['cash' => 'fa-money-bill-wave', 'card' => 'fa-credit-card', 'bank_transfer' => 'fa-building-columns', 'insurance' => 'fa-user-shield'];
$cancel_url = $patient ? patientAccountUrl($patient['id']) : 'patient_balance.php';

$pageTitle = 'إضافة دفعة';
$pageIcon = 'fas fa-hand-holding-dollar';
$pageSubtitle = $patient ? 'المريض: ' . $patient['name'] : 'اختر المريض ثم سجّل الدفعة';
$asset = fn($file) => '../assets/' . $file . '?v=' . filemtime(__DIR__ . '/../../assets/' . $file);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="<?= $asset('css/add-payment.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50 pay-body">
    <?php include __DIR__ . '/role_header.php'; ?>

    <main class="pay max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($error_message): ?>
            <div class="pay-error" role="alert"><i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>

        <?php if (!$patient): ?>
            <p style="margin-bottom: 12px;"><a href="../doctor/walkin.php" class="edsm-link"><i class="fas fa-cash-register"></i> دفعة بدون ملف مريض (استشارة، إلصاق جسر...)</a></p>
            <section class="pay-card pay-pick">
                <h2><i class="fas fa-user"></i> لمن الدفعة؟</h2>
                <select id="patientSelect" aria-label="المريض">
                    <option value="">اختر المريض...</option>
                    <?php foreach ($patients as $p): ?>
                        <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name']) ?>" data-phone="<?= htmlspecialchars((string)$p['phone']) ?>"><?= htmlspecialchars($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($debtors): ?>
                    <h3>عليهم مبالغ مستحقة</h3>
                    <div class="pay-debtors">
                        <?php foreach ($debtors as $d): ?>
                            <a href="?action=add_payment&amp;patient_id=<?= $d['id'] ?>">
                                <span><b><?= htmlspecialchars($d['name']) ?></b><small dir="ltr"><?= htmlspecialchars((string)$d['phone']) ?></small></span>
                                <strong><?= $money($d['balance']) ?> ل.س</strong>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <div class="pay-layout">
                <form method="POST" id="payForm" class="pay-main" novalidate>
                    <input type="hidden" name="action" value="add_payment">
                    <input type="hidden" name="patient_id" value="<?= $patient['id'] ?>">

                    <div class="pay-card pay-patient">
                        <span class="pay-avatar"><?= htmlspecialchars(mb_substr(trim($patient['name']), 0, 1)) ?></span>
                        <span class="pay-who"><b><?= htmlspecialchars($patient['name']) ?></b><small dir="ltr"><?= htmlspecialchars((string)$patient['phone']) ?></small></span>
                        <a href="?action=add_payment" class="pay-link"><i class="fas fa-rotate"></i> تغيير المريض</a>
                    </div>

                        <div class="pay-cols">
                        <section class="pay-card">
                            <h2><i class="fas fa-tooth"></i> العلاج</h2>
                            <div class="pay-treatments" role="radiogroup" aria-label="العلاج">
                                <?php $settled_count = count(array_filter($treatments, fn($t) => $t['settled'])); ?>
                                <?php foreach ($treatments as $t): ?>
                                    <label class="pay-treatment<?= $t['settled'] ? ' is-settled' : '' ?>"<?= $t['settled'] && $t['id'] != $selected && $settled_count < count($treatments) ? ' hidden' : '' ?>>
                                        <input type="radio" name="treatment_id" value="<?= $t['id'] ?>" data-cost="<?= $t['cost'] ?>" data-left="<?= $t['left'] ?>"<?= $t['id'] == $selected ? ' checked' : '' ?>>
                                        <span class="pay-t-info">
                                            <b><?= htmlspecialchars($t['type_name']) ?></b>
                                            <small><?= date('d/m/Y', strtotime($t['treatment_date'])) ?><?= trim((string)$t['treatment_details']) !== '' ? ' · ' . htmlspecialchars(mb_strimwidth($t['treatment_details'], 0, 60, '…', 'UTF-8')) : '' ?></small>
                                            <?php if ($t['cost'] > 0): ?>
                                                <i class="pay-bar"><i style="width: <?= min(100, round($t['paid'] / $t['cost'] * 100)) ?>%"></i></i>
                                            <?php endif; ?>
                                        </span>
                                        <span class="pay-t-money">
                                            <?php if ($t['cost'] <= 0): ?>
                                                <strong class="is-muted">بلا تكلفة</strong>
                                            <?php elseif ($t['settled']): ?>
                                                <strong class="is-ok"><i class="fas fa-check"></i> مسدَّد</strong>
                                            <?php else: ?>
                                                <strong><?= $money($t['left']) ?> ل.س</strong>
                                            <?php endif; ?>
                                            <?php if ($t['cost'] > 0): ?><small>من <?= $money($t['cost']) ?></small><?php endif; ?>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                                <label class="pay-treatment">
                                    <input type="radio" name="treatment_id" value="0" data-cost="0" data-left="0"<?= !$treatments || $posted('treatment_id') === '0' ? ' checked' : '' ?>>
                                    <span class="pay-t-info">
                                        <b>دفعة على الحساب</b>
                                        <small>دون علاج محدد: تُحسب رصيداً للمريض وتُخصم من علاجاته</small>
                                    </span>
                                </label>
                            </div>
                            <?php if ($settled_count && $settled_count < count($treatments)): ?>
                                <button type="button" class="pay-link" id="showSettled">عرض العلاجات المسدَّدة (<?= $settled_count ?>)</button>
                            <?php endif; ?>
                        </section>

                        <div class="pay-col">
                        <section class="pay-card">
                            <h2><i class="fas fa-coins"></i> <label for="addAmount">المبلغ</label></h2>
                            <div class="pay-amount">
                                <input type="text" inputmode="decimal" name="amount" id="addAmount" data-money autocomplete="off" dir="ltr" placeholder="0" value="<?= htmlspecialchars($posted('amount')) ?>">
                                <span>ل.س</span>
                            </div>
                            <div class="pay-quick" id="quick">
                                <button type="button" data-pct="100">كامل المتبقي</button>
                                <button type="button" data-pct="50">النصف</button>
                                <button type="button" data-pct="25">الربع</button>
                            </div>
                            <p class="pay-after" id="after" aria-live="polite"></p>

                            <h3>طريقة الدفع</h3>
                            <div class="pay-methods" role="radiogroup" aria-label="طريقة الدفع">
                                <?php foreach ($payment_methods as $value => $label): ?>
                                    <label><input type="radio" name="payment_method" value="<?= $value ?>"<?= $method === $value ? ' checked' : '' ?>><span><i class="fas <?= $method_icons[$value] ?>"></i><?= $label ?></span></label>
                                <?php endforeach; ?>
                            </div>

                            <details class="pay-more"<?= $receipt !== '' || $notes !== '' || $payment_date !== $today ? ' open' : '' ?>>
                                <summary><i class="fas fa-sliders"></i> التاريخ ورقم الإيصال والملاحظات <small>(تاريخ اليوم افتراضياً)</small></summary>
                                <div class="pay-fields">
                                    <label>تاريخ الدفعة<input type="date" name="payment_date" id="addDate" min="2000-01-01" max="<?= $today ?>" value="<?= htmlspecialchars($payment_date) ?>"></label>
                                    <label>رقم الإيصال<input type="text" name="receipt_number" maxlength="50" autocomplete="off" value="<?= htmlspecialchars($receipt) ?>"></label>
                                    <label class="is-wide">ملاحظات<textarea name="notes" rows="2"><?= htmlspecialchars($notes) ?></textarea></label>
                                </div>
                            </details>
                        </section>

                        <div class="pay-submit">
                            <p class="pay-issue" id="issue" role="alert" hidden></p>
                            <button type="submit" id="addPaymentSubmit" class="pay-btn is-primary"><i class="fas fa-check"></i> <span id="submitLabel">تسجيل الدفعة</span></button>
                            <a href="<?= htmlspecialchars($cancel_url) ?>" class="pay-btn">إلغاء</a>
                        </div>
                        </div>
                        </div>
                </form>

                <aside class="pay-side">
                    <section class="pay-card">
                        <h2><i class="fas fa-wallet"></i> حساب المريض</h2>
                        <dl class="pay-summary">
                            <div><dt>إجمالي التكاليف</dt><dd><?= $money($total_cost) ?></dd></div>
                            <div class="is-ok"><dt>المدفوع</dt><dd><?= $money($total_paid) ?></dd></div>
                            <div class="is-total <?= $balance > 0 ? 'is-due' : 'is-ok' ?>"><dt><?= $balance < 0 ? 'رصيد زائد' : 'المتبقي' ?></dt><dd><?= $money(abs($balance)) ?> ل.س</dd></div>
                        </dl>
                        <a href="<?= htmlspecialchars(patientAccountUrl($patient['id'])) ?>" class="pay-link"><i class="fas fa-user"></i> ملف المريض</a>
                        <a href="patient_balance_details.php?id=<?= $patient['id'] ?>" class="pay-link"><i class="fas fa-file-invoice-dollar"></i> تفاصيل الرصيد</a>
                    </section>
                    <section class="pay-card">
                        <h2><i class="fas fa-clock-rotate-left"></i> آخر الدفعات</h2>
                        <?php if (!$recent): ?>
                            <p class="pay-none">لا توجد دفعات سابقة.</p>
                        <?php else: ?>
                            <ul class="pay-recent">
                                <?php foreach ($recent as $r): ?>
                                    <li><span><?= date('d/m/Y', strtotime($r['payment_date'])) ?><small><?= $payment_methods[$r['payment_method']] ?? htmlspecialchars($r['payment_method']) ?></small></span><b><?= $money($r['amount']) ?></b></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </section>
                </aside>
            </div>
        <?php endif; ?>
    </main>

    <script src="<?= $asset('js/patient-search.js') ?>"></script>
    <script src="<?= $asset('js/money-input.js') ?>"></script>
    <script>
    (function () {
        const $ = s => document.querySelector(s);
        const select = $('#patientSelect');
        if (select) {
            const search = PatientSearch.attach(select, { inputId: 'paymentPatientSearch', inputClass: 'pay-search' });
            select.addEventListener('change', () => {
                if (select.value) location.href = '?action=add_payment&patient_id=' + encodeURIComponent(select.value);
            });
            // المؤشر جاهز للكتابة، والقائمة تبقى مغلقة كي لا تغطي اختصارات المرضى
            search.input.focus();
            search.input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
            return;
        }

        const form = $('#payForm'), amount = $('#addAmount');
        if (!amount) return;
        const money = n => Math.round(n).toLocaleString('en-US') + ' ل.س';
        const picked = () => form.querySelector('input[name="treatment_id"]:checked');
        const left = () => +(picked()?.dataset.left || 0);

        function update() {
            const t = picked(), value = MoneyInput.value(amount) || 0;
            const costed = t && +t.dataset.cost > 0;
            $('#quick').hidden = !costed || left() <= 0;
            document.querySelectorAll('#quick button').forEach(b =>
                b.classList.toggle('on', value > 0 && value === Math.round(left() * b.dataset.pct / 100)));
            const after = $('#after'), rest = left() - value;
            after.textContent = !costed || !value ? ''
                : rest > 0 ? 'المتبقي على العلاج بعد الدفعة: ' + money(rest)
                : rest < 0 ? 'المبلغ يزيد على المتبقي بمقدار ' + money(-rest) + ' ويُحسب رصيداً للمريض'
                : 'يصبح العلاج مسدَّداً بالكامل';
            after.className = 'pay-after' + (rest < 0 ? ' is-warn' : rest === 0 && value ? ' is-ok' : '');
            $('#submitLabel').textContent = value > 0 ? 'تسجيل دفعة ' + money(value) : 'تسجيل الدفعة';
            $('#issue').hidden = true;
        }

        form.addEventListener('change', e => {
            update();
            // بعد اختيار العلاج ينتقل المؤشر إلى المبلغ
            if (e.target.name === 'treatment_id') amount.focus({ preventScroll: true });
        });
        amount.addEventListener('input', update);
        $('#quick').addEventListener('click', e => {
            const b = e.target.closest('button');
            if (!b) return;
            amount.value = MoneyInput.format(Math.round(left() * b.dataset.pct / 100));
            update();
            amount.focus({ preventScroll: true }); // Enter يحفظ مباشرة
        });
        $('#showSettled')?.addEventListener('click', e => {
            document.querySelectorAll('.pay-treatment').forEach(el => { el.hidden = false; });
            e.target.remove();
        });

        let saving = false;
        form.addEventListener('submit', e => {
            const problem = !picked() ? 'اختر العلاج الذي تخصه الدفعة'
                : !(MoneyInput.value(amount) > 0) ? 'أدخل مبلغ الدفعة' : '';
            if (problem || saving) {
                e.preventDefault();
                if (problem) {
                    $('#issue').textContent = problem;
                    $('#issue').hidden = false;
                    (picked() ? amount : form.querySelector('input[name="treatment_id"]')).focus();
                }
                return;
            }
            saving = true;
            $('#addPaymentSubmit').disabled = true;
        });
        window.addEventListener('pageshow', e => {
            if (e.persisted) { saving = false; $('#addPaymentSubmit').disabled = false; }
        });

        update();
        if (picked()) amount.focus({ preventScroll: true });
    })();
    </script>
</body>
</html>
