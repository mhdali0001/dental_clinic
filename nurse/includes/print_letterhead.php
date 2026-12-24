<?php // ترويسة التقرير المطبوع (تنسيقها في assets/css/patient-profile.css). المتغيرات: $ppTitle, $file_number ?>
<header class="pp-letterhead">
    <div class="pp-letterhead-brand">
        <img src="../assets/img/edsm-icon.png" alt="">
        <div><strong>EDSM</strong><span>Dental Clinic Management System</span></div>
    </div>
    <div class="pp-letterhead-meta">
        <h2><?= htmlspecialchars($ppTitle) ?></h2>
        <div>رقم الملف: <span class="edsm-num"><?= $file_number ?></span> · تاريخ الطباعة: <span class="edsm-num"><?= date('d/m/Y') ?></span></div>
        <div>طُبع بواسطة: <?= htmlspecialchars($_SESSION['full_name'] ?? '') ?></div>
    </div>
</header>
