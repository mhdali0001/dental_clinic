<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('admin');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// تحديد التبويب النشط
$active_tab = $_GET['tab'] ?? '';
if (!in_array($active_tab, ['treatment_types', 'treatment_options', 'treatment_stages', 'price_settings'], true)) {
    $active_tab = 'treatment_types';
}

// Header configuration
$pageTitle = 'العلاجات والأسعار';
$pageIcon = 'fas fa-tags';
$pageSubtitle = 'أنواع العلاج وخياراته ومراحله وأسعاره';
$currentPage = 'settings';
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .fade-in { animation: fadeIn 0.5s ease-in; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        
        .tab-content { display: none; }
        .tab-content.active { display: block; }
        
        .tab-button.active {
            background-color: #3b82f6;
            color: white;
            border-color: #3b82f6;
        }
        
        .settings-card {
            background: white;
            border-radius: 12px;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            border: 1px solid #e5e7eb;
            transition: all 0.3s ease;
        }
        
        .settings-card:hover {
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
            transform: translateY(-2px);
        }
        
        .action-button {
            transition: all 0.2s ease;
        }
        
        .action-button:hover {
            transform: scale(1.05);
        }
        
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background-color: rgba(0,0,0,0.5);
            backdrop-filter: blur(4px);
        }
        
        .modal-content {
            background-color: white;
            margin: 5% auto;
            padding: 0;
            border-radius: 12px;
            width: 90%;
            max-width: 600px;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        }
        
        .price-item.is-changed { border-color: #f59e0b; background: #fffbeb; }
        .price-item.is-invalid { border-color: #dc2626; background: #fef2f2; }
        .price-item.is-changed .price-note { color: #b45309; font-weight: 600; }
        .price-item.is-invalid .price-note { color: #dc2626; font-weight: 600; }

        /* الحقل المحدد لا يختفي خلف الشريط العلوي أو شريط التأكيد */
        html { scroll-padding: 8rem 0 9rem; }

        /* شريط التأكيد يبقى ظاهراً أسفل الشاشة أثناء تصفح قائمة الأسعار */
        .price-bar {
            position: sticky;
            bottom: 12px;
            z-index: 20;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 24px;
            padding: 12px 20px;
            background: white;
            border: 1px solid #d1d5db;
            border-radius: 12px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.2);
        }
        .price-bar button:disabled { opacity: 0.5; cursor: not-allowed; }
    </style>
</head>
<body class="bg-gray-50">
    <?php include 'includes/admin_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        
        <!-- Navigation Tabs -->
        <div class="mb-8">
            <nav class="flex flex-wrap gap-3">
                <button class="tab-button px-6 py-3 rounded-lg border font-medium transition <?= $active_tab === 'treatment_types' ? 'active' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' ?>" 
                        onclick="switchTab('treatment_types')">
                    <i class="fas fa-list ml-2"></i>
                    أنواع العلاج
                </button>
                <button class="tab-button px-6 py-3 rounded-lg border font-medium transition <?= $active_tab === 'treatment_options' ? 'active' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' ?>" 
                        onclick="switchTab('treatment_options')">
                    <i class="fas fa-cog ml-2"></i>
                    خيارات العلاج
                </button>
                <button class="tab-button px-6 py-3 rounded-lg border font-medium transition <?= $active_tab === 'treatment_stages' ? 'active' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' ?>"
                        onclick="switchTab('treatment_stages')">
                    <i class="fas fa-tasks ml-2"></i>
                    مراحل العلاج
                </button>
                <button class="tab-button px-6 py-3 rounded-lg border font-medium transition <?= $active_tab === 'price_settings' ? 'active' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' ?>"
                        onclick="switchTab('price_settings')">
                    <i class="fas fa-money-bill-wave ml-2"></i>
                    إعدادات الأسعار
                </button>
            </nav>
        </div>

        <!-- Tab Contents -->
        <div id="treatment_types_content" class="tab-content <?= $active_tab === 'treatment_types' ? 'active' : '' ?>">
            <div class="settings-card p-6 fade-in">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-list text-blue-600 ml-2"></i>
                        إدارة أنواع العلاج
                    </h3>
                    <button onclick="openAddTreatmentTypeModal()" class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg transition action-button">
                        <i class="fas fa-plus ml-1"></i>
                        إضافة نوع علاج جديد
                    </button>
                </div>
                
                <div id="treatmentTypesList">
                    <!-- سيتم تحميل القائمة هنا بواسطة JavaScript -->
                </div>
            </div>
        </div>

        <div id="treatment_options_content" class="tab-content <?= $active_tab === 'treatment_options' ? 'active' : '' ?>">
            <div class="settings-card p-6 fade-in">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-cog text-orange-600 ml-2"></i>
                        إدارة خيارات العلاج
                    </h3>
                    <button onclick="openAddTreatmentOptionModal()" class="bg-orange-500 hover:bg-orange-600 text-white px-4 py-2 rounded-lg transition action-button">
                        <i class="fas fa-plus ml-1"></i>
                        إضافة خيار علاج جديد
                    </button>
                </div>
                
                <div id="treatmentOptionsList">
                    <!-- سيتم تحميل القائمة هنا بواسطة JavaScript -->
                </div>
            </div>
        </div>

        <div id="treatment_stages_content" class="tab-content <?= $active_tab === 'treatment_stages' ? 'active' : '' ?>">
            <div class="settings-card p-6 fade-in">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-tasks text-purple-600 ml-2"></i>
                        إدارة مراحل العلاج
                    </h3>
                    <button onclick="openAddTreatmentStageModal()" class="bg-purple-500 hover:bg-purple-600 text-white px-4 py-2 rounded-lg transition action-button">
                        <i class="fas fa-plus ml-1"></i>
                        إضافة مرحلة علاج جديدة
                    </button>
                </div>
                
                <div id="treatmentStagesList">
                    <!-- سيتم تحميل القائمة هنا بواسطة JavaScript -->
                </div>
            </div>
        </div>

        <div id="price_settings_content" class="tab-content <?= $active_tab === 'price_settings' ? 'active' : '' ?>">
            <div class="settings-card p-6 fade-in">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-money-bill-wave text-green-600 ml-2"></i>
                        إعدادات الأسعار العامة
                    </h3>
                    <div class="flex items-center space-x-3 space-x-reverse">
                        <button onclick="bulkUpdatePrices()" class="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-lg transition action-button">
                            <i class="fas fa-calculator ml-1"></i>
                            تحديث جماعي للأسعار
                        </button>
                    </div>
                </div>

                <!-- Price Statistics -->
                <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                    <div class="bg-blue-50 border border-blue-200 rounded-lg p-4">
                        <div class="flex items-center">
                            <div class="bg-blue-500 p-3 rounded-full text-white ml-3">
                                <i class="fas fa-list-ul"></i>
                            </div>
                            <div>
                                <p class="text-sm text-blue-600 font-medium">إجمالي الخيارات</p>
                                <p id="totalOptions" class="text-2xl font-bold text-blue-800">-</p>
                            </div>
                        </div>
                    </div>

                    <div class="bg-green-50 border border-green-200 rounded-lg p-4">
                        <div class="flex items-center">
                            <div class="bg-green-500 p-3 rounded-full text-white ml-3">
                                <i class="fas fa-check-circle"></i>
                            </div>
                            <div>
                                <p class="text-sm text-green-600 font-medium">بأسعار محددة</p>
                                <p id="optionsWithPrice" class="text-2xl font-bold text-green-800">-</p>
                            </div>
                        </div>
                    </div>

                    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
                        <div class="flex items-center">
                            <div class="bg-red-500 p-3 rounded-full text-white ml-3">
                                <i class="fas fa-exclamation-triangle"></i>
                            </div>
                            <div>
                                <p class="text-sm text-red-600 font-medium">بدون أسعار</p>
                                <p id="optionsWithoutPrice" class="text-2xl font-bold text-red-800">-</p>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Price Management Tools -->
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <!-- Quick Price Setting -->
                    <div class="bg-white border border-gray-200 rounded-lg p-6">
                        <h4 class="text-lg font-semibold text-gray-800 mb-4">
                            <i class="fas fa-bolt text-yellow-500 ml-2"></i>
                            تحديد الأسعار السريع
                        </h4>
                        <div class="space-y-4">
                            <div>
                                <label class="block text-gray-700 font-medium mb-2">نوع العلاج</label>
                                <select id="quickPriceTypeSelect" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                    <option value="">اختر نوع العلاج...</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-gray-700 font-medium mb-2">السعر الموحد (ليرة سورية)</label>
                                <input type="text" inputmode="decimal" id="quickPriceValue" data-money dir="ltr" style="text-align: right;" autocomplete="off" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" placeholder="0.00">
                            </div>
                            <button onclick="applyQuickPrice()" class="w-full bg-yellow-500 hover:bg-yellow-600 text-white py-3 rounded-lg transition">
                                تطبيق السعر على جميع خيارات هذا النوع
                            </button>
                        </div>
                    </div>

                    <!-- Price Analysis -->
                    <div class="bg-white border border-gray-200 rounded-lg p-6">
                        <h4 class="text-lg font-semibold text-gray-800 mb-4">
                            <i class="fas fa-chart-pie text-purple-500 ml-2"></i>
                            تحليل الأسعار
                        </h4>
                        <div id="priceAnalysis" class="space-y-3">
                            <!-- سيتم تحميل التحليل هنا -->
                        </div>
                    </div>
                </div>

                <!-- Treatment Options Price List -->
                <div class="mt-8">
                    <h4 class="text-lg font-semibold text-gray-800 mb-4">
                        <i class="fas fa-list text-blue-500 ml-2"></i>
                        قائمة أسعار خيارات العلاج
                    </h4>
                    <form id="priceForm" novalidate>
                        <div id="priceSettingsList" class="space-y-6">
                            <!-- سيتم تحميل القائمة هنا -->
                        </div>
                        <div class="price-bar">
                            <span id="priceBarText" class="font-medium text-gray-700" aria-live="polite"></span>
                            <span class="flex gap-3">
                                <button type="button" id="priceUndo" onclick="undoPrices()" hidden class="px-6 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">تراجع</button>
                                <button type="submit" id="priceSave" disabled class="px-6 py-2 bg-green-600 text-white font-semibold rounded-lg hover:bg-green-700 transition">
                                    <i class="fas fa-check ml-1"></i>
                                    تأكيد التعديل
                                </button>
                            </span>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Modals will be added here via JavaScript -->
    <div id="modalContainer"></div>

    <script src="../assets/js/money-input.js?v=<?= filemtime(__DIR__ . '/../assets/js/money-input.js') ?>"></script>
    <script>
        let currentActiveTab = '<?= $active_tab ?>';
        
        // Switch between tabs
        function switchTab(tabName) {
            // Hide all tab contents
            document.querySelectorAll('.tab-content').forEach(content => {
                content.classList.remove('active');
            });
            
            // Remove active class from all tab buttons
            document.querySelectorAll('.tab-button').forEach(button => {
                button.classList.remove('active');
                button.classList.add('bg-white', 'text-gray-700', 'border-gray-300', 'hover:bg-gray-50');
            });
            
            // Show selected tab content
            document.getElementById(tabName + '_content').classList.add('active');
            
            // Add active class to selected tab button
            event.currentTarget.classList.add('active');
            event.currentTarget.classList.remove('bg-white', 'text-gray-700', 'border-gray-300', 'hover:bg-gray-50');
            
            currentActiveTab = tabName;
            
            // Update URL without page reload
            const url = new URL(window.location);
            url.searchParams.set('tab', tabName);
            window.history.pushState({}, '', url);
            
            // Load content for the active tab
            loadTabContent(tabName);
        }
        
        // Load content for specific tab
        function loadTabContent(tabName) {
            switch(tabName) {
                case 'treatment_types':
                    loadTreatmentTypes();
                    break;
                case 'treatment_options':
                    loadTreatmentOptions();
                    break;
                case 'treatment_stages':
                    loadTreatmentStages();
                    break;
                case 'price_settings':
                    loadPriceSettings();
                    break;
            }
        }
        
        // Load treatment types
        async function loadTreatmentTypes() {
            try {
                const response = await fetch('treatment_types_management.php?action=get_all');
                const data = await response.json();
                
                if (data.success) {
                    displayTreatmentTypes(data.data);
                } else {
                    console.error('Error loading treatment types:', data.message);
                }
            } catch (error) {
                console.error('Error loading treatment types:', error);
            }
        }
        
        // Display treatment types
        function displayTreatmentTypes(types) {
            const container = document.getElementById('treatmentTypesList');
            
            if (!types || types.length === 0) {
                container.innerHTML = '<p class="text-gray-500 text-center py-8">لا توجد أنواع علاج مسجلة</p>';
                return;
            }
            
            let html = '<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">';
            
            types.forEach(type => {
                html += `
                    <div class="bg-white border border-gray-200 rounded-lg p-4 hover:shadow-md transition">
                        <div class="flex items-center justify-between mb-3">
                            <div class="flex items-center">
                                <i class="${esc(type.icon_class || 'fas fa-tooth')} ${esc(type.icon_color || 'text-blue-600')} text-xl ml-2"></i>
                                <span class="font-semibold text-gray-900">${esc(type.name_ar)}</span>
                            </div>
                            <div class="flex items-center space-x-2 space-x-reverse">
                                <button onclick="editTreatmentType('${esc(type.code)}')" class="text-blue-600 hover:text-blue-800 p-1">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button onclick="deleteTreatmentType('${esc(type.code)}')" class="text-red-600 hover:text-red-800 p-1">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </div>
                        <p class="text-sm text-gray-600 mb-2">${esc(type.description_ar || 'لا يوجد وصف')}</p>
                        <div class="flex items-center justify-between text-xs text-gray-500">
                            <span>الترتيب: ${type.display_order || 0}</span>
                            <span class="px-2 py-1 rounded-full ${type.is_active == 1 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}">
                                ${type.is_active == 1 ? 'نشط' : 'غير نشط'}
                            </span>
                        </div>
                    </div>
                `;
            });
            
            html += '</div>';
            container.innerHTML = html;
        }
        
        // Load treatment options
        async function loadTreatmentOptions() {
            try {
                const response = await fetch('treatment_options_management.php?action=get_all');
                const data = await response.json();
                
                if (data.success) {
                    displayTreatmentOptions(data.data);
                } else {
                    console.error('Error loading treatment options:', data.message);
                }
            } catch (error) {
                console.error('Error loading treatment options:', error);
            }
        }
        
        // Display treatment options
        function displayTreatmentOptions(options) {
            const container = document.getElementById('treatmentOptionsList');
            
            if (!options || options.length === 0) {
                container.innerHTML = '<p class="text-gray-500 text-center py-8">لا توجد خيارات علاج مسجلة</p>';
                return;
            }
            
            // Group options by treatment type
            const grouped = {};
            options.forEach(option => {
                if (!grouped[option.treatment_type_code]) {
                    grouped[option.treatment_type_code] = [];
                }
                grouped[option.treatment_type_code].push(option);
            });
            
            let html = '<div class="space-y-6">';
            
            Object.keys(grouped).forEach(typeCode => {
                html += `
                    <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                        <h4 class="font-semibold text-gray-800 mb-4 flex items-center">
                            <i class="fas fa-folder text-orange-600 ml-2"></i>
                            ${esc(grouped[typeCode][0].treatment_type_name || typeCode)}
                        </h4>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                `;
                
                grouped[typeCode].forEach(option => {
                    const price = MoneyInput.format(Number(option.price || 0));
                    html += `
                        <div class="bg-white border border-gray-200 rounded p-3">
                            <div class="flex items-center justify-between mb-2">
                                <div>
                                    <span class="font-medium text-gray-900">${esc(option.name_ar)}</span>
                                    <div class="text-sm font-semibold text-green-600 mt-1">
                                        <i class="fas fa-money-bill-wave ml-1"></i>
                                        ${price} ليرة سورية${option.price_unit === 'jaw' ? ' <span class="text-xs text-gray-500">(للفك الواحد)</span>' : option.price_unit === 'mouth' ? ' <span class="text-xs text-gray-500">(للفم كاملاً)</span>' : ''}
                                    </div>
                                </div>
                                <div class="flex items-center space-x-2 space-x-reverse">
                                    <button onclick="editTreatmentOption('${esc(option.treatment_type_code)}', '${esc(option.option_code)}')" class="text-blue-600 hover:text-blue-800 text-sm">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <button onclick="deleteTreatmentOption('${esc(option.treatment_type_code)}', '${esc(option.option_code)}')" class="text-red-600 hover:text-red-800 text-sm">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                            <p class="text-sm text-gray-600">${esc(option.description_ar || 'لا يوجد وصف')}</p>
                            <div class="flex items-center justify-between text-xs text-gray-500 mt-2">
                                <span>الترتيب: ${option.display_order || 0}</span>
                                <span class="px-2 py-1 rounded-full ${option.is_active == 1 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}">
                                    ${option.is_active == 1 ? 'نشط' : 'غير نشط'}
                                </span>
                            </div>
                        </div>
                    `;
                });
                
                html += `
                        </div>
                    </div>
                `;
            });
            
            html += '</div>';
            container.innerHTML = html;
        }
        
        // Load treatment stages
        async function loadTreatmentStages() {
            try {
                const response = await fetch('treatment_stages_management.php?action=get_all');
                const data = await response.json();
                
                if (data.success) {
                    displayTreatmentStages(data.data);
                } else {
                    console.error('Error loading treatment stages:', data.message);
                }
            } catch (error) {
                console.error('Error loading treatment stages:', error);
            }
        }
        
        // Display treatment stages
        function displayTreatmentStages(stages) {
            const container = document.getElementById('treatmentStagesList');

            if (!stages || stages.length === 0) {
                container.innerHTML = '<p class="text-gray-500 text-center py-8">لا توجد مراحل علاج مسجلة</p>';
                return;
            }

            // Group stages by treatment option
            const grouped = {};
            stages.forEach(stage => {
                const optionKey = stage.treatment_option_id;
                if (!grouped[optionKey]) {
                    grouped[optionKey] = {
                        option_name: stage.treatment_option_name || stage.option_name || 'خيار غير محدد',
                        stages: []
                    };
                }
                grouped[optionKey].stages.push(stage);
            });

            let html = '<div class="space-y-6">';

            Object.keys(grouped).forEach(optionId => {
                const optionData = grouped[optionId];
                // Sort stages by stage_order
                optionData.stages.sort((a, b) => (a.stage_order || 0) - (b.stage_order || 0));

                html += `
                    <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                        <h4 class="font-semibold text-gray-800 mb-4 flex items-center">
                            <i class="fas fa-folder text-purple-600 ml-2"></i>
                            ${esc(optionData.option_name)}
                        </h4>
                        <div class="space-y-3">
                `;

                optionData.stages.forEach(stage => {
                    html += `
                        <div class="bg-white border border-gray-200 rounded p-3">
                            <div class="flex items-center justify-between mb-2">
                                <div class="flex items-center">
                                    <span class="bg-blue-100 text-blue-800 text-xs font-medium px-2 py-1 rounded-full ml-2">
                                        ${stage.stage_order}
                                    </span>
                                    <span class="font-medium text-gray-900">${esc(stage.title_ar)}</span>
                                </div>
                                <div class="flex items-center space-x-2 space-x-reverse">
                                    <button onclick="editTreatmentStage(${stage.treatment_option_id}, ${stage.stage_order})" class="text-blue-600 hover:text-blue-800 text-sm">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <button onclick="deleteTreatmentStage(${stage.treatment_option_id}, ${stage.stage_order})" class="text-red-600 hover:text-red-800 text-sm">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </div>
                            </div>
                            <p class="text-sm text-gray-600 mb-2">${esc(stage.description_ar || 'لا يوجد وصف')}</p>
                            <div class="flex items-center justify-between text-xs text-gray-500">
                                <span>المدة: ${esc(stage.duration_ar || 'غير محددة')}</span>
                                <span class="px-2 py-1 rounded-full ${stage.is_active == 1 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}">
                                    ${stage.is_active == 1 ? 'نشط' : 'غير نشط'}
                                </span>
                            </div>
                        </div>
                    `;
                });

                html += `
                        </div>
                    </div>
                `;
            });

            html += '</div>';
            container.innerHTML = html;
        }
        
        // Treatment Types Modal Functions
        async function openAddTreatmentTypeModal() {
            await showTreatmentTypeModal('add');
        }
        
        async function editTreatmentType(code) {
            await showTreatmentTypeModal('edit', code);
        }
        
        async function deleteTreatmentType(code) {
            if (confirm('هل أنت متأكد من حذف نوع العلاج؟ سيتم حذف جميع الخيارات والمراحل المرتبطة به.')) {
                try {
                    const formData = new FormData();
                    formData.append('action', 'delete');
                    formData.append('code', code);
                    
                    const response = await fetch('treatment_types_management.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if (result.success) {
                        showMessage(result.message, 'success');
                        loadTreatmentTypes();
                    } else {
                        showMessage(result.message, 'error');
                    }
                } catch (error) {
                    showMessage('حدث خطأ أثناء الحذف', 'error');
                    console.error('Error:', error);
                }
            }
        }
        
        async function showTreatmentTypeModal(mode, code = null) {
            let modalTitle = mode === 'add' ? 'إضافة نوع علاج جديد' : 'تعديل نوع العلاج';
            let data = null;
            
            if (mode === 'edit' && code) {
                try {
                    const response = await fetch(`treatment_types_management.php?action=get_one&code=${encodeURIComponent(code)}`);
                    const result = await response.json();
                    if (!result.success) {
                        showMessage(result.message, 'error');
                        return;
                    }
                    data = result.data;
                } catch (error) {
                    console.error('Error fetching treatment type:', error);
                    return;
                }
            }
            
            // Get icon options
            let iconOptions = '';
            try {
                const response = await fetch('treatment_types_management.php?action=get_icon_options');
                const result = await response.json();
                if (result.success) {
                    result.data.forEach(icon => {
                        const selected = (data && data.icon_class === icon.class) ? 'selected' : '';
                        iconOptions += `<option value="${esc(icon.class)}" data-color="${esc(icon.color)}" ${selected}>${esc(icon.name)}</option>`;
                    });
                }
            } catch (error) {
                console.error('Error fetching icons:', error);
            }
            
            const modalHtml = `
                <div class="modal" id="treatmentTypeModal">
                    <div class="modal-content">
                        <div class="bg-blue-600 text-white p-4 rounded-t-lg">
                            <div class="flex justify-between items-center">
                                <h3 class="text-xl font-bold">${modalTitle}</h3>
                                <button onclick="closeModal('treatmentTypeModal')" class="text-white hover:text-gray-200">
                                    <i class="fas fa-times text-xl"></i>
                                </button>
                            </div>
                        </div>
                        
                        <form id="treatmentTypeForm" class="p-6">
                            <input type="hidden" name="action" value="${mode}">
                            ${mode === 'edit' ? `<input type="hidden" name="original_code" value="${esc(code)}">` : ''}
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">كود نوع العلاج *</label>
                                    <input type="text" name="code" value="${esc(data?.code)}" required
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="مثال: cleaning">
                                </div>
                                
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">اسم نوع العلاج *</label>
                                    <input type="text" name="name_ar" value="${esc(data?.name_ar)}" required
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="مثال: تنظيف الأسنان">
                                </div>
                            </div>
                            
                            <div class="mb-4">
                                <label class="block text-gray-700 font-semibold mb-2">الوصف</label>
                                <textarea name="description_ar" rows="3"
                                          class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                          placeholder="وصف مختصر لنوع العلاج...">${esc(data?.description_ar)}</textarea>
                            </div>
                            
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">الأيقونة</label>
                                    <select name="icon_class" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="">اختر أيقونة...</option>
                                        ${iconOptions}
                                    </select>
                                </div>
                                
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">لون الأيقونة</label>
                                    <select name="icon_color" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="text-blue-600" ${data && data.icon_color === 'text-blue-600' ? 'selected' : ''}>أزرق</option>
                                        <option value="text-green-600" ${data && data.icon_color === 'text-green-600' ? 'selected' : ''}>أخضر</option>
                                        <option value="text-red-600" ${data && data.icon_color === 'text-red-600' ? 'selected' : ''}>أحمر</option>
                                        <option value="text-purple-600" ${data && data.icon_color === 'text-purple-600' ? 'selected' : ''}>بنفسجي</option>
                                        <option value="text-yellow-600" ${data && data.icon_color === 'text-yellow-600' ? 'selected' : ''}>أصفر</option>
                                        <option value="text-orange-600" ${data && data.icon_color === 'text-orange-600' ? 'selected' : ''}>برتقالي</option>
                                    </select>
                                </div>
                                
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">ترتيب العرض</label>
                                    <input type="number" name="display_order" value="${data ? data.display_order || 0 : 0}" min="0"
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                            </div>
                            
                            <div class="mb-6">
                                <label class="flex items-center">
                                    <input type="checkbox" name="is_active" ${!data || data.is_active == 1 ? 'checked' : ''} 
                                           class="rounded border-gray-300 text-blue-600 shadow-sm focus:border-blue-300 focus:ring focus:ring-blue-200">
                                    <span class="mr-2 text-gray-700">نشط</span>
                                </label>
                            </div>
                            
                            <div class="flex justify-end space-x-4 space-x-reverse">
                                <button type="button" onclick="closeModal('treatmentTypeModal')" 
                                        class="px-6 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">
                                    إلغاء
                                </button>
                                <button type="submit" class="px-6 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700 transition">
                                    ${mode === 'add' ? 'إضافة' : 'تحديث'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            `;
            
            document.getElementById('modalContainer').innerHTML = modalHtml;
            document.getElementById('treatmentTypeModal').style.display = 'block';
            
            // Attach form submit event
            document.getElementById('treatmentTypeForm').addEventListener('submit', handleTreatmentTypeSubmit);
        }
        
        async function handleTreatmentTypeSubmit(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            
            try {
                const response = await fetch('treatment_types_management.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    closeModal('treatmentTypeModal');
                    loadTreatmentTypes();
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('حدث خطأ أثناء الحفظ', 'error');
                console.error('Error:', error);
            }
        }
        
        // Treatment Options Modal Functions
        async function openAddTreatmentOptionModal() {
            await showTreatmentOptionModal('add');
        }
        
        async function editTreatmentOption(treatmentTypeCode, optionCode) {
            await showTreatmentOptionModal('edit', treatmentTypeCode, optionCode);
        }
        
        async function deleteTreatmentOption(treatmentTypeCode, optionCode) {
            if (confirm('هل أنت متأكد من حذف خيار العلاج؟')) {
                try {
                    const formData = new FormData();
                    formData.append('action', 'delete');
                    formData.append('treatment_type_code', treatmentTypeCode);
                    formData.append('option_code', optionCode);
                    
                    const response = await fetch('treatment_options_management.php', {
                        method: 'POST',
                        body: formData
                    });
                    
                    const result = await response.json();
                    
                    if (result.success) {
                        showMessage(result.message, 'success');
                        loadTreatmentOptions();
                    } else {
                        showMessage(result.message, 'error');
                    }
                } catch (error) {
                    showMessage('حدث خطأ أثناء الحذف', 'error');
                    console.error('Error:', error);
                }
            }
        }
        
        async function showTreatmentOptionModal(mode, treatmentTypeCode = null, optionCode = null) {
            let modalTitle = mode === 'add' ? 'إضافة خيار علاج جديد' : 'تعديل خيار العلاج';
            let data = null;
            
            if (mode === 'edit' && treatmentTypeCode && optionCode) {
                try {
                    const response = await fetch(`treatment_options_management.php?action=get_one&treatment_type_code=${encodeURIComponent(treatmentTypeCode)}&option_code=${encodeURIComponent(optionCode)}`);
                    const result = await response.json();
                    if (!result.success) {
                        showMessage(result.message, 'error');
                        return;
                    }
                    data = result.data;
                } catch (error) {
                    console.error('Error fetching treatment option:', error);
                    return;
                }
            }
            
            // Get treatment types
            let treatmentTypeOptions = '';
            try {
                const response = await fetch('treatment_options_management.php?action=get_treatment_types');
                const result = await response.json();
                if (result.success) {
                    result.data.forEach(type => {
                        const selected = (data && data.treatment_type_code === type.code) ? 'selected' : '';
                        treatmentTypeOptions += `<option value="${esc(type.code)}" ${selected}>${esc(type.name_ar)}</option>`;
                    });
                }
            } catch (error) {
                console.error('Error fetching treatment types:', error);
            }
            
            const modalHtml = `
                <div class="modal" id="treatmentOptionModal">
                    <div class="modal-content">
                        <div class="bg-orange-600 text-white p-4 rounded-t-lg">
                            <div class="flex justify-between items-center">
                                <h3 class="text-xl font-bold">${modalTitle}</h3>
                                <button onclick="closeModal('treatmentOptionModal')" class="text-white hover:text-gray-200">
                                    <i class="fas fa-times text-xl"></i>
                                </button>
                            </div>
                        </div>
                        
                        <form id="treatmentOptionForm" class="p-6">
                            <input type="hidden" name="action" value="${mode}">
                            ${mode === 'edit' ? `
                                <input type="hidden" name="original_treatment_type_code" value="${esc(treatmentTypeCode)}">
                                <input type="hidden" name="original_option_code" value="${esc(optionCode)}">
                            ` : ''}
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">نوع العلاج *</label>
                                    <select name="treatment_type_code" required
                                            class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="">اختر نوع العلاج...</option>
                                        ${treatmentTypeOptions}
                                    </select>
                                </div>
                                
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">كود الخيار *</label>
                                    <input type="text" name="option_code" value="${esc(data?.option_code)}" required
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="مثال: basic_cleaning">
                                </div>
                            </div>
                            
                            <div class="mb-4">
                                <label class="block text-gray-700 font-semibold mb-2">اسم الخيار *</label>
                                <input type="text" name="name_ar" value="${esc(data?.name_ar)}" required
                                       class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                       placeholder="مثال: تنظيف أساسي">
                            </div>

                            <div class="mb-4">
                                <label class="block text-gray-700 font-semibold mb-2">الوصف</label>
                                <textarea name="description_ar" rows="3"
                                          class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                          placeholder="وصف مفصل للخيار...">${esc(data?.description_ar)}</textarea>
                            </div>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">السعر (ليرة سورية)</label>
                                    <input type="text" inputmode="decimal" name="price" value="${esc(data?.price)}" data-money dir="ltr" style="text-align: right;" autocomplete="off"
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="0.00">
                                </div>
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">يُحسب السعر</label>
                                    <select name="price_unit" class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="tooth">للسن الواحد (× عدد الأسنان)</option>
                                        <option value="jaw" ${data?.price_unit === 'jaw' ? 'selected' : ''}>للفك الواحد (× عدد الفكوك)</option>
                                        <option value="mouth" ${data?.price_unit === 'mouth' ? 'selected' : ''}>للفم كاملاً (سعر ثابت، ويُحدَّد كل الأسنان)</option>
                                    </select>
                                </div>
                            </div>
                            
                            <div class="grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">ترتيب العرض</label>
                                    <input type="number" name="display_order" value="${data ? data.display_order || 0 : 0}" min="0"
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                </div>
                                
                                <div>
                                    <label class="flex items-center mt-8">
                                        <input type="checkbox" name="is_active" ${!data || data.is_active == 1 ? 'checked' : ''} 
                                               class="rounded border-gray-300 text-blue-600 shadow-sm focus:border-blue-300 focus:ring focus:ring-blue-200">
                                        <span class="mr-2 text-gray-700">نشط</span>
                                    </label>
                                </div>
                            </div>
                            
                            <div class="flex justify-end space-x-4 space-x-reverse">
                                <button type="button" onclick="closeModal('treatmentOptionModal')" 
                                        class="px-6 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">
                                    إلغاء
                                </button>
                                <button type="submit" class="px-6 py-2 bg-orange-600 text-white rounded-lg hover:bg-orange-700 transition">
                                    ${mode === 'add' ? 'إضافة' : 'تحديث'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            `;
            
            document.getElementById('modalContainer').innerHTML = modalHtml;
            document.getElementById('treatmentOptionModal').style.display = 'block';
            MoneyInput.attach(document.querySelector('#treatmentOptionForm [name="price"]'));
            
            // Attach form submit event
            document.getElementById('treatmentOptionForm').addEventListener('submit', handleTreatmentOptionSubmit);
        }
        
        async function handleTreatmentOptionSubmit(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            
            try {
                const response = await fetch('treatment_options_management.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    closeModal('treatmentOptionModal');
                    loadTreatmentOptions();
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('حدث خطأ أثناء الحفظ', 'error');
                console.error('Error:', error);
            }
        }
        
        // Treatment Stages Modal Functions
        async function openAddTreatmentStageModal() {
            await showTreatmentStageModal('add');
        }
        
        async function editTreatmentStage(treatmentOptionId, stageOrder) {
            await showTreatmentStageModal('edit', treatmentOptionId, stageOrder);
        }

        async function deleteTreatmentStage(treatmentOptionId, stageOrder) {
            if (confirm('هل أنت متأكد من حذف مرحلة العلاج؟ سيتم إعادة ترتيب المراحل المتبقية.')) {
                try {
                    const formData = new FormData();
                    formData.append('action', 'delete');
                    formData.append('treatment_option_id', treatmentOptionId);
                    formData.append('stage_order', stageOrder);

                    const response = await fetch('treatment_stages_management.php', {
                        method: 'POST',
                        body: formData
                    });

                    const result = await response.json();

                    if (result.success) {
                        showMessage(result.message, 'success');
                        loadTreatmentStages();
                    } else {
                        showMessage(result.message, 'error');
                    }
                } catch (error) {
                    showMessage('حدث خطأ أثناء الحذف', 'error');
                    console.error('Error:', error);
                }
            }
        }
        
        async function showTreatmentStageModal(mode, treatmentOptionId = null, stageOrder = null) {
            let modalTitle = mode === 'add' ? 'إضافة مرحلة علاج جديدة' : 'تعديل مرحلة العلاج';
            let data = null;

            if (mode === 'edit' && treatmentOptionId && stageOrder) {
                try {
                    const response = await fetch(`treatment_stages_management.php?action=get_one&treatment_option_id=${treatmentOptionId}&stage_order=${stageOrder}`);
                    const result = await response.json();
                    if (!result.success) {
                        showMessage(result.message, 'error');
                        return;
                    }
                    data = result.data;
                } catch (error) {
                    console.error('Error fetching treatment stage:', error);
                    return;
                }
            }

            // Get treatment options
            let treatmentOptionsHtml = '';
            try {
                const response = await fetch('treatment_stages_management.php?action=get_treatment_options');
                const result = await response.json();
                if (result.success) {
                    result.data.forEach(option => {
                        const selected = (data && data.treatment_option_id === option.id) ? 'selected' : '';
                        treatmentOptionsHtml += `<option value="${option.id}" ${selected}>${esc(option.full_name || option.name_ar)}</option>`;
                    });
                }
            } catch (error) {
                console.error('Error fetching treatment options:', error);
            }
            
            const modalHtml = `
                <div class="modal" id="treatmentStageModal">
                    <div class="modal-content">
                        <div class="bg-purple-600 text-white p-4 rounded-t-lg">
                            <div class="flex justify-between items-center">
                                <h3 class="text-xl font-bold">${modalTitle}</h3>
                                <button onclick="closeModal('treatmentStageModal')" class="text-white hover:text-gray-200">
                                    <i class="fas fa-times text-xl"></i>
                                </button>
                            </div>
                        </div>
                        
                        <form id="treatmentStageForm" class="p-6">
                            <input type="hidden" name="action" value="${mode}">
                            ${mode === 'edit' ? `
                                <input type="hidden" name="original_treatment_option_id" value="${treatmentOptionId}">
                                <input type="hidden" name="original_stage_order" value="${stageOrder}">
                            ` : ''}

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">خيار العلاج *</label>
                                    <select name="treatment_option_id" required
                                            class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500">
                                        <option value="">اختر خيار العلاج...</option>
                                        ${treatmentOptionsHtml}
                                    </select>
                                </div>
                                
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">ترتيب المرحلة</label>
                                    <input type="number" name="stage_order" value="${esc(data?.stage_order)}" min="1"
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="اتركه فارغاً للإضافة في النهاية">
                                </div>
                            </div>
                            
                            <div class="mb-4">
                                <label class="block text-gray-700 font-semibold mb-2">عنوان المرحلة *</label>
                                <input type="text" name="title_ar" value="${esc(data?.title_ar)}" required
                                       class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                       placeholder="مثال: الفحص الأولي">
                            </div>
                            
                            <div class="mb-4">
                                <label class="block text-gray-700 font-semibold mb-2">وصف المرحلة</label>
                                <textarea name="description_ar" rows="3"
                                          class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                          placeholder="وصف مفصل للمرحلة والإجراءات المطلوبة...">${esc(data?.description_ar)}</textarea>
                            </div>
                            
                            <div class="grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label class="block text-gray-700 font-semibold mb-2">المدة المتوقعة</label>
                                    <input type="text" name="duration_ar" value="${esc(data?.duration_ar)}"
                                           class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500"
                                           placeholder="مثال: 30 دقيقة">
                                </div>
                                
                                <div>
                                    <label class="flex items-center mt-8">
                                        <input type="checkbox" name="is_active" ${!data || data.is_active == 1 ? 'checked' : ''} 
                                               class="rounded border-gray-300 text-blue-600 shadow-sm focus:border-blue-300 focus:ring focus:ring-blue-200">
                                        <span class="mr-2 text-gray-700">نشط</span>
                                    </label>
                                </div>
                            </div>
                            
                            <div class="flex justify-end space-x-4 space-x-reverse">
                                <button type="button" onclick="closeModal('treatmentStageModal')" 
                                        class="px-6 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">
                                    إلغاء
                                </button>
                                <button type="submit" class="px-6 py-2 bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition">
                                    ${mode === 'add' ? 'إضافة' : 'تحديث'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            `;
            
            document.getElementById('modalContainer').innerHTML = modalHtml;
            document.getElementById('treatmentStageModal').style.display = 'block';
            
            // Attach form submit event
            document.getElementById('treatmentStageForm').addEventListener('submit', handleTreatmentStageSubmit);
        }
        
        async function handleTreatmentStageSubmit(e) {
            e.preventDefault();
            
            const formData = new FormData(e.target);
            
            try {
                const response = await fetch('treatment_stages_management.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    showMessage(result.message, 'success');
                    closeModal('treatmentStageModal');
                    loadTreatmentStages();
                } else {
                    showMessage(result.message, 'error');
                }
            } catch (error) {
                showMessage('حدث خطأ أثناء الحفظ', 'error');
                console.error('Error:', error);
            }
        }
        
        // Utility functions
        const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));

        // طلب إلى ملفات الإدارة: يعيد النتيجة، أو يرمي خطأ برسالة مناسبة للعرض
        async function api(url, fields) {
            const response = await fetch(url, fields ? { method: 'POST', body: new URLSearchParams(fields) } : undefined);
            let result;
            try {
                result = await response.json();
            } catch (error) {
                throw new Error(response.redirected ? 'انتهت الجلسة، سجّل الدخول من جديد' : 'تعذّر تنفيذ العملية، أعد المحاولة');
            }
            if (!result.success) throw new Error(result.message || 'تعذّر تنفيذ العملية');
            return result;
        }

        function closeModal(modalId) {
            document.getElementById(modalId).style.display = 'none';
        }
        
        function showMessage(message, type = 'info') {
            const messageDiv = document.createElement('div');
            messageDiv.style.zIndex = 1100; // فوق النوافذ (1000) حتى تظهر أخطاء الحفظ
            messageDiv.className = `fixed top-4 right-4 p-4 rounded-lg shadow-lg ${
                type === 'success' ? 'bg-green-100 border border-green-400 text-green-700' :
                type === 'error' ? 'bg-red-100 border border-red-400 text-red-700' :
                'bg-blue-100 border border-blue-400 text-blue-700'
            }`;
            messageDiv.innerHTML = `
                <div class="flex items-center">
                    <i class="fas ${type === 'success' ? 'fa-check-circle' : type === 'error' ? 'fa-exclamation-triangle' : 'fa-info-circle'} ml-2"></i>
                    ${esc(message)}
                </div>
            `;
            
            document.body.appendChild(messageDiv);
            
            setTimeout(() => {
                document.body.removeChild(messageDiv);
            }, 5000);
        }
        
        // ---------- الأسعار: تُعدَّل في القائمة مباشرة، ولا يُحفظ شيء قبل زر "تأكيد التعديل" ----------
        const formatPrice = value => `${Number(value || 0).toLocaleString('en-US', { maximumFractionDigits: 2 })} ل.س`;
        // من 0 إلى أكبر قيمة يقبلها العمود treatment_options.price
        const isValidPrice = value => value >= 0 && value <= 99999999.99; // والخانة الفارغة NaN

        const priceInputs = () => [...document.querySelectorAll('#priceSettingsList .price-input')];
        const changedPrices = () => priceInputs().filter(input => MoneyInput.value(input) !== Number(input.dataset.saved));

        async function loadPriceSettings(force = false) {
            // العودة إلى التبويب لا تمسح تعديلات لم تُؤكَّد بعد
            if (!force && changedPrices().length) return;
            try {
                const [options, types] = await Promise.all([
                    api('treatment_options_management.php?action=get_all'),
                    api('treatment_types_management.php?action=get_all')
                ]);
                const select = document.getElementById('quickPriceTypeSelect');
                const selectedType = select.value;
                select.innerHTML = '<option value="">اختر نوع العلاج...</option>'
                    + types.data.map(type => `<option value="${esc(type.code)}">${esc(type.name_ar)}</option>`).join('');
                select.value = selectedType;
                renderPriceList(options.data);
                renderPriceSummary(options.data);
            } catch (error) {
                showMessage(error.message, 'error');
            }
        }

        function renderPriceList(options) {
            const groups = {};
            options.forEach(option => {
                groups[option.treatment_type_code] = groups[option.treatment_type_code] || { name: option.treatment_type_name, options: [] };
                groups[option.treatment_type_code].options.push(option);
            });

            document.getElementById('priceSettingsList').innerHTML = Object.keys(groups).map(code => `
                <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                    <h5 class="font-semibold text-gray-800 mb-4 flex flex-wrap gap-2 items-center justify-between">
                        <span><i class="fas fa-folder text-blue-600 ml-2"></i>${esc(groups[code].name || code)}</span>
                        <button type="button" onclick="setTypePrice('${esc(code)}')" class="bg-blue-500 hover:bg-blue-600 text-white px-3 py-1 rounded text-sm">
                            تحديد سعر موحد
                        </button>
                    </h5>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                        ${groups[code].options.map(option => `
                            <label class="price-item block bg-white border border-gray-200 rounded p-3">
                                <span class="block font-medium text-gray-900 text-sm mb-2">${esc(option.name_ar)}${option.is_active == 1 ? '' : ' <span class="text-xs text-red-600">(غير نشط)</span>'}</span>
                                <span class="flex items-center">
                                    <input type="text" class="price-input w-full p-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500" inputmode="decimal" data-money dir="ltr" style="text-align: right;" autocomplete="off"
                                           value="${Number(option.price || 0)}" data-id="${option.id}" data-saved="${Number(option.price || 0)}">
                                    <span class="text-sm text-gray-500 mr-2 whitespace-nowrap">ل.س${option.price_unit === 'jaw' ? ' / فك' : option.price_unit === 'mouth' ? ' / الفم' : ''}</span>
                                </span>
                                <small class="price-note block text-xs mt-1 text-gray-500"></small>
                            </label>`).join('')}
                    </div>
                </div>`).join('') || '<p class="text-gray-500 text-center py-8">لا توجد خيارات علاج</p>';
            priceInputs().forEach(input => MoneyInput.attach(input));
            updatePriceBar();
        }

        function updatePriceBar() {
            const changed = changedPrices();
            const invalid = changed.filter(input => !isValidPrice(MoneyInput.value(input)));
            priceInputs().forEach(input => {
                const isChanged = changed.includes(input), isInvalid = invalid.includes(input), price = MoneyInput.value(input);
                input.closest('.price-item').classList.toggle('is-changed', isChanged && !isInvalid);
                input.closest('.price-item').classList.toggle('is-invalid', isInvalid);
                input.closest('.price-item').querySelector('.price-note').textContent = isInvalid ? 'سعر غير صحيح'
                    : isChanged ? `من ${formatPrice(input.dataset.saved)} إلى ${formatPrice(price)}`
                    : price > 0 ? formatPrice(price) : 'بدون سعر';
            });
            document.getElementById('priceBarText').textContent = invalid.length ? 'صحّح الأسعار المحددة بالأحمر أولاً'
                : changed.length ? `أسعار معدّلة لم تُحفظ بعد: ${changed.length}`
                : 'عدّل الأسعار أعلاه ثم اضغط «تأكيد التعديل»';
            document.getElementById('priceSave').disabled = !changed.length || invalid.length > 0;
            document.getElementById('priceUndo').hidden = !changed.length;
        }

        function undoPrices() {
            priceInputs().forEach(input => input.value = MoneyInput.format(input.dataset.saved));
            updatePriceBar();
        }

        async function savePrices(event) {
            event.preventDefault();
            const saveButton = document.getElementById('priceSave');
            if (saveButton.disabled) return;
            saveButton.disabled = true; // لا يُرسل التعديل مرتين
            try {
                const prices = Object.fromEntries(changedPrices().map(input => [input.dataset.id, MoneyInput.value(input)]));
                const result = await api('treatment_options_management.php', { action: 'update_prices', prices: JSON.stringify(prices) });
                showMessage(result.message, 'success');
                await loadPriceSettings(true);
            } catch (error) {
                showMessage(error.message, 'error');
                updatePriceBar();
            }
        }

        function renderPriceSummary(options) {
            const prices = options.map(option => Number(option.price || 0)).filter(price => price > 0);
            document.getElementById('totalOptions').textContent = options.length;
            document.getElementById('optionsWithPrice').textContent = prices.length;
            document.getElementById('optionsWithoutPrice').textContent = options.length - prices.length;

            const total = prices.reduce((sum, price) => sum + price, 0);
            document.getElementById('priceAnalysis').innerHTML = [
                ['أقل سعر', prices.length ? Math.min(...prices) : 0, 'text-green-600'],
                ['أعلى سعر', prices.length ? Math.max(...prices) : 0, 'text-blue-600'],
                ['متوسط السعر', prices.length ? total / prices.length : 0, 'text-purple-600'],
                ['إجمالي القيمة', total, 'text-orange-600']
            ].map(([label, value, color]) => `
                <div class="flex justify-between items-center py-2 border-b text-sm">
                    <span class="text-gray-600">${label}:</span>
                    <span class="font-semibold ${color}">${formatPrice(value)}</span>
                </div>`).join('');
        }

        // زر "تحديد سعر موحد" بجانب كل نوع: ينقل إلى نموذج السعر الموحد وفيه زر التطبيق
        function setTypePrice(typeCode) {
            document.getElementById('quickPriceTypeSelect').value = typeCode;
            const input = document.getElementById('quickPriceValue');
            input.scrollIntoView({ block: 'center' });
            input.focus();
        }

        // عملية تغيّر عدة أسعار دفعة واحدة، بعد التأكيد
        async function changePrices(question, fields) {
            if (changedPrices().length) {
                showMessage('لديك أسعار معدّلة لم تُحفظ. أكّد التعديل أو تراجع عنه أولاً.', 'error');
                return false;
            }
            if (!confirm(question)) return false;
            try {
                const result = await api('treatment_options_management.php', fields);
                showMessage(result.message, 'success');
                await loadPriceSettings(true);
                return true;
            } catch (error) {
                showMessage(error.message, 'error');
                return false;
            }
        }

        async function applyQuickPrice() {
            const select = document.getElementById('quickPriceTypeSelect');
            const input = document.getElementById('quickPriceValue');
            const price = MoneyInput.value(input);
            if (!select.value || !isValidPrice(price)) {
                showMessage('يرجى اختيار نوع العلاج وإدخال سعر صحيح', 'error');
                return;
            }
            const done = await changePrices(`تطبيق السعر ${formatPrice(price)} على جميع خيارات «${select.selectedOptions[0].textContent}»؟`,
                { action: 'bulk_update_price', treatment_type_code: select.value, price });
            if (done) input.value = '';
        }

        async function applyBulkChange(question, fields) {
            if (await changePrices(question, fields)) closeModal('bulkUpdateModal');
        }

        function applyPercentage(changeType, inputId) {
            const percentage = parseFloat(document.getElementById(inputId).value);
            if (!(percentage > 0) || (changeType === 'decrease' && percentage >= 100)) {
                showMessage(changeType === 'increase' ? 'يرجى إدخال نسبة زيادة صحيحة' : 'يرجى إدخال نسبة خصم صحيحة (1-99)', 'error');
                return;
            }
            applyBulkChange(changeType === 'increase' ? `زيادة جميع الأسعار بنسبة ${percentage}%؟` : `خصم ${percentage}% من جميع الأسعار؟`,
                { action: 'apply_percentage_change', change_type: changeType, percentage });
        }

        function applyMinimumPrice() {
            const price = MoneyInput.value(document.getElementById('minimumPrice'));
            if (!isValidPrice(price)) {
                showMessage('يرجى إدخال حد أدنى صحيح للسعر', 'error');
                return;
            }
            applyBulkChange(`رفع كل سعر أقل من ${formatPrice(price)} إلى هذا المبلغ؟\n\nيشمل ذلك الخيارات التي بدون سعر.`,
                { action: 'apply_minimum_price', minimum_price: price });
        }

        function roundPrices(roundTo) {
            applyBulkChange(`تقريب جميع الأسعار لأقرب ${roundTo} ل.س؟`, { action: 'round_prices', round_to: roundTo });
        }

        function bulkUpdatePrices() {
            const modalHtml = `
                <div class="modal" id="bulkUpdateModal">
                    <div class="modal-content">
                        <div class="bg-green-600 text-white p-4 rounded-t-lg">
                            <div class="flex justify-between items-center">
                                <h3 class="text-xl font-bold">تحديث جماعي للأسعار</h3>
                                <button onclick="closeModal('bulkUpdateModal')" class="text-white hover:text-gray-200">
                                    <i class="fas fa-times text-xl"></i>
                                </button>
                            </div>
                        </div>

                        <div class="p-6">
                            <div class="mb-6">
                                <h4 class="text-lg font-semibold text-gray-800 mb-4">خيارات التحديث الجماعي</h4>

                                <div class="space-y-4">
                                    <div class="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                        <h5 class="font-semibold text-blue-800 mb-3">زيادة نسبية على جميع الأسعار</h5>
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <label class="block text-gray-700 font-medium mb-2">نسبة الزيادة (%)</label>
                                                <input type="number" id="percentageIncrease" step="0.1" min="0" class="w-full p-3 border border-gray-300 rounded-lg" placeholder="10.5">
                                            </div>
                                            <div class="flex items-end">
                                                <button onclick="applyPercentage('increase', 'percentageIncrease')" class="w-full bg-blue-500 hover:bg-blue-600 text-white py-3 rounded-lg">
                                                    تطبيق الزيادة
                                                </button>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
                                        <h5 class="font-semibold text-red-800 mb-3">خصم نسبي على جميع الأسعار</h5>
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <label class="block text-gray-700 font-medium mb-2">نسبة الخصم (%)</label>
                                                <input type="number" id="percentageDecrease" step="0.1" min="0" max="100" class="w-full p-3 border border-gray-300 rounded-lg" placeholder="5.0">
                                            </div>
                                            <div class="flex items-end">
                                                <button onclick="applyPercentage('decrease', 'percentageDecrease')" class="w-full bg-red-500 hover:bg-red-600 text-white py-3 rounded-lg">
                                                    تطبيق الخصم
                                                </button>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                                        <h5 class="font-semibold text-yellow-800 mb-3">تعيين حد أدنى للأسعار</h5>
                                        <div class="grid grid-cols-2 gap-4">
                                            <div>
                                                <label class="block text-gray-700 font-medium mb-2">الحد الأدنى (ليرة سورية)</label>
                                                <input type="text" inputmode="decimal" id="minimumPrice" data-money dir="ltr" style="text-align: right;" autocomplete="off" class="w-full p-3 border border-gray-300 rounded-lg" placeholder="100.00">
                                            </div>
                                            <div class="flex items-end">
                                                <button onclick="applyMinimumPrice()" class="w-full bg-yellow-500 hover:bg-yellow-600 text-white py-3 rounded-lg">
                                                    تطبيق الحد الأدنى
                                                </button>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="bg-purple-50 border border-purple-200 rounded-lg p-4">
                                        <h5 class="font-semibold text-purple-800 mb-3">تقريب الأسعار</h5>
                                        <div class="grid grid-cols-3 gap-2">
                                            <button onclick="roundPrices(10)" class="bg-purple-500 hover:bg-purple-600 text-white py-2 rounded-lg text-sm">
                                                تقريب لأقرب 10
                                            </button>
                                            <button onclick="roundPrices(50)" class="bg-purple-500 hover:bg-purple-600 text-white py-2 rounded-lg text-sm">
                                                تقريب لأقرب 50
                                            </button>
                                            <button onclick="roundPrices(100)" class="bg-purple-500 hover:bg-purple-600 text-white py-2 rounded-lg text-sm">
                                                تقريب لأقرب 100
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="flex justify-end">
                                <button onclick="closeModal('bulkUpdateModal')" class="px-6 py-2 bg-gray-300 text-gray-700 rounded-lg hover:bg-gray-400 transition">
                                    إغلاق
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            `;

            document.getElementById('modalContainer').innerHTML = modalHtml;
            document.getElementById('bulkUpdateModal').style.display = 'block';
            MoneyInput.attach(document.getElementById('minimumPrice'));
        }

        document.getElementById('priceForm').addEventListener('submit', savePrices);
        document.getElementById('priceSettingsList').addEventListener('input', updatePriceBar);
        window.addEventListener('beforeunload', event => {
            if (changedPrices().length) event.preventDefault();
        });

        // Initialize page
        document.addEventListener('DOMContentLoaded', function() {
            loadTabContent(currentActiveTab);
        });
    </script>
</body>
</html>