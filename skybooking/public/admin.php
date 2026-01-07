<?php
require_once '../includes/config.php';

// Перевірка авторизації та прав адміністратора
requireLogin();
if (!isAdmin()) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

// ----------------------------------------------------
// 1. НАЛАШТУВАННЯ ТАБЛИЦЬ І АНАЛІЗ ЗАПИТУ
// ----------------------------------------------------

$table = getGet('table', 'customers');
$allowed = ['customers', 'flights', 'bookings', 'tickets', 'airports', 'airlines', 'passengers', 'payments'];

if (!in_array($table, $allowed)) {
    $table = 'customers';
}

// Отримання колонок таблиці (для фільтрації та відображення)
$cols = [];
try {
    $stmt = $pdo->prepare("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_KEY FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION");
    $stmt->execute([DB_NAME, $table]);
    $cols = $stmt->fetchAll();
} catch (Exception $e) {
    $cols = [];
}


/**
 * Функція для розширеної перевірки існування клієнта, бронювань, квитків та рейсів.
 */
function checkCustomerBookingStatus($pdo, $email_or_id) {
    $status = [
        'customer_found' => false, 
        'booking_found' => false, 
        'ticket_found' => false, 
        'flight_found' => false,
        'customer_id' => null,
        'booking_ids' => [],
        'ticket_flight_ids' => []
    ];

    try {
        // 1. Шукаємо клієнта
        $search_param = '%' . $email_or_id . '%';
        $customer_sql = "SELECT customer_id FROM customers WHERE email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR customer_id = ?";
        $stmt = $pdo->prepare($customer_sql);
        $stmt->execute([$search_param, $search_param, $search_param, $email_or_id]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($customer) {
            $status['customer_found'] = true;
            $status['customer_id'] = $customer['customer_id'];

            // 2. Перевіряємо бронювання
            $booking_sql = "SELECT booking_id FROM bookings WHERE customer_id = ?";
            $stmt = $pdo->prepare($booking_sql);
            $stmt->execute([$customer['customer_id']]);
            $booking_ids = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

            if (!empty($booking_ids)) {
                $status['booking_found'] = true;
                $status['booking_ids'] = $booking_ids;
                
                // 3. Перевіряємо квитки та отримуємо їхні flight_id
                $placeholders = implode(',', array_fill(0, count($booking_ids), '?'));
                // ВИПРАВЛЕНО: ВИКОРИСТОВУЄМО ticket_id
                $ticket_sql = "SELECT TRIM(flight_id) as flight_id FROM tickets WHERE booking_id IN ({$placeholders}) AND flight_id IS NOT NULL";
                $stmt = $pdo->prepare($ticket_sql);
                $stmt->execute($booking_ids);
                $flight_ids = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
                
                if (!empty($flight_ids)) {
                    $status['ticket_found'] = true;
                    $status['ticket_flight_ids'] = array_unique($flight_ids);

                    // 4. Перевіряємо існування рейсів
                    $flight_placeholders = implode(',', array_fill(0, count($flight_ids), '?'));
                    $flight_check_sql = "SELECT COUNT(*) FROM flights WHERE TRIM(flight_id) IN ({$flight_placeholders})";
                    $stmt = $pdo->prepare($flight_check_sql);
                    $stmt->execute($flight_ids);

                    if ($stmt->fetchColumn() > 0) {
                         $status['flight_found'] = true; 
                    }
                }
            }
        }
    } catch (Exception $e) {
        // Ігноруємо помилки перевірки
    }
    return $status;
}


// ----------------------------------------------------
// 2. СПЕЦІАЛЬНИЙ ПОШУК: Який клієнт куди летів (LEFT JOIN з TRIM + CAST)
// ----------------------------------------------------

$client_query = getGet('client_query', '');
$report_rows = [];
$is_report_mode = !empty($client_query);

if ($is_report_mode) {
    // Спочатку знаходимо ID клієнта, щоб використати його для ізоляції
    $status_check = checkCustomerBookingStatus($pdo, $client_query);
    $customer_id_list = $status_check['customer_found'] ? [$status_check['customer_id']] : [];
    
    // Якщо ID знайдено, виконуємо JOIN
    if (!empty($customer_id_list)) {
        $id_placeholders = implode(',', array_fill(0, count($customer_id_list), '?'));

        $report_sql = "
            SELECT 
                c.customer_id,
                c.first_name AS customer_first_name,
                c.last_name AS customer_last_name,
                c.email AS customer_email,
                -- ВИПРАВЛЕНО: ЗАМІНА t.ticket_number НА t.ticket_id
                t.ticket_id AS ticket_number,
                f.flight_number,
                f.departure_time,
                a_dep.city AS departure_city,
                a_arr.city AS arrival_city,
                al.name AS airline_name
            FROM 
                customers c
            LEFT JOIN 
                bookings b ON TRIM(CAST(c.customer_id AS CHAR)) = TRIM(CAST(b.customer_id AS CHAR)) 
            LEFT JOIN 
                tickets t ON TRIM(CAST(b.booking_id AS CHAR)) = TRIM(CAST(t.booking_id AS CHAR))     
            LEFT JOIN 
                passengers p ON TRIM(CAST(t.passenger_id AS CHAR)) = TRIM(CAST(p.passenger_id AS CHAR)) 
            LEFT JOIN 
                flights f ON TRIM(CAST(t.flight_id AS CHAR)) = TRIM(CAST(f.flight_id AS CHAR))       
            LEFT JOIN 
                airports a_dep ON TRIM(CAST(f.departure_airport_id AS CHAR)) = TRIM(CAST(a_dep.airport_id AS CHAR)) 
            LEFT JOIN 
                airports a_arr ON TRIM(CAST(f.arrival_airport_id AS CHAR)) = TRIM(CAST(a_arr.airport_id AS CHAR)) 
            LEFT JOIN 
                airlines al ON TRIM(CAST(f.airline_id AS CHAR)) = TRIM(CAST(al.airline_id AS CHAR))
            WHERE
                c.customer_id IN ({$id_placeholders})
                AND b.booking_id IS NOT NULL AND t.ticket_id IS NOT NULL
            LIMIT 500"; 
        
        try {
            $report_stmt = $pdo->prepare($report_sql);
            $report_stmt->execute($customer_id_list);
            $report_rows = $report_stmt->fetchAll();
        } catch (Exception $e) {
            $report_rows = [];
            // echo "Фінальна помилка SQL: " . $e->getMessage();
        }
    }
}


// ----------------------------------------------------
// 3. ОБРОБКА ФІЛЬТРІВ (Тільки якщо НЕ в режимі звіту)
// ----------------------------------------------------
$rows = [];
if (!$is_report_mode) {
    // Фільтри та сортування для стандартного перегляду таблиць
    $where = [];
    $params = [];
    foreach ($cols as $c) {
        $val = getGet('f_' . $c['COLUMN_NAME'], '');
        if ($val !== '') {
            $where[] = "" . $c['COLUMN_NAME'] . " LIKE ?";
            $params[] = '%' . $val . '%';
        }
    }
    
    $order_by = getGet('sort_by', '');
    $order_dir = strtoupper(getGet('sort_dir', 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
    
    $sql = "SELECT * FROM $table";
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    if ($order_by) $sql .= " ORDER BY " . addslashes($order_by) . " $order_dir";
    $sql .= " LIMIT 1000";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } catch (Exception $e) {
        $rows = [];
    }
}

$page_title = 'Адмін-панель - SkyBooking';
require_once '../includes/header.php';

$tableIcons = [
    'customers' => '👥', 'passengers' => '🧳', 'flights' => '✈️', 'airports' => '🏢',
    'airlines' => '🛫', 'bookings' => '📋', 'tickets' => '🎫', 'payments' => '💳'
];
$tableNames = [
    'customers' => 'Клієнти', 'passengers' => 'Пасажири', 'flights' => 'Рейси', 'airports' => 'Аеропорти',
    'airlines' => 'Авіакомпанії', 'bookings' => 'Бронювання', 'tickets' => 'Квитки', 'payments' => 'Платежі'
];
?>

<style>
/* --------------------
   ОРИГІНАЛЬНІ CSS СТИЛІ 
   -------------------- */
.admin-container {
    max-width: 1400px;
    margin: 2rem auto;
    padding: 0 1.5rem;
}
.admin-header {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 2rem;
    border-radius: 12px;
    margin-bottom: 2rem;
    box-shadow: 0 10px 40px rgba(102, 126, 234, 0.3);
}
.admin-header h1 {
    font-size: 2.5rem;
    margin-bottom: 0.5rem;
    display: flex;
    align-items: center;
    gap: 1rem;
}
.admin-stats {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 1rem;
    margin-bottom: 2rem;
}
.stat-card {
    background: white;
    padding: 1.5rem;
    border-radius: 12px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    transition: transform 0.3s ease, box-shadow 0.3s ease;
}
.stat-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 25px rgba(0,0,0,0.12);
}
.stat-icon {
    font-size: 2.5rem;
    margin-bottom: 0.5rem;
}
.stat-value {
    font-size: 2rem;
    font-weight: bold;
    color: var(--primary-color);
}
.stat-label {
    color: var(--gray-text);
    font-size: 0.9rem;
}
.admin-nav {
    background: white;
    padding: 1rem;
    border-radius: 12px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
    margin-bottom: 2rem;
}
.admin-nav-tabs {
    display: flex;
    gap: 0.5rem;
    flex-wrap: wrap;
}
.admin-nav-tab {
    padding: 0.75rem 1.5rem;
    background: #f8f9fa;
    color: var(--dark-text);
    text-decoration: none;
    border-radius: 8px;
    font-weight: 500;
    transition: all 0.3s ease;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.admin-nav-tab:hover {
    background: var(--primary-color);
    color: white;
    transform: translateY(-2px);
}
.admin-nav-tab.active {
    background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
    color: white;
    box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
}
.admin-content {
    background: white;
    padding: 2rem;
    border-radius: 12px;
    box-shadow: 0 4px 15px rgba(0,0,0,0.08);
}
.content-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 2rem;
    padding-bottom: 1rem;
    border-bottom: 2px solid var(--border-color);
}
.content-title {
    font-size: 1.8rem;
    color: var(--dark-text);
    display: flex;
    align-items: center;
    gap: 0.75rem;
}
</style>

<div class="admin-container">
    <div class="admin-header">
        <h1>🔧 Адмін-панель</h1>
        <p style="opacity: 0.9; margin: 0.5rem 0;">Управління системою бронювання SkyBooking</p>
        <div style="margin-top: 1rem; display: flex; gap: 1rem; flex-wrap: wrap;">
            <a href="admin_stats.php" class="btn" style="background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: white; padding: 0.75rem 1.5rem; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; gap: 0.5rem; font-weight: 600; box-shadow: 0 4px 12px rgba(245, 158, 11, 0.3); transition: all 0.3s;">
                📊 Статистика та аналітика
            </a>
            <a href="flight-map.php" class="btn" style="background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: white; padding: 0.75rem 1.5rem; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center; gap: 0.5rem; font-weight: 600; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3); transition: all 0.3s;">
                🌍 Карта рейсів
            </a>
        </div>
    </div>

    <div class="admin-stats">
        <div class="stat-card">
            <div class="stat-icon">👥</div>
            <div class="stat-value"><?php
                $stmt = $pdo->query("SELECT COUNT(*) FROM customers");
                echo $stmt->fetchColumn();
            ?></div>
            <div class="stat-label">Клієнтів</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">✈️</div>
            <div class="stat-value"><?php
                $stmt = $pdo->query("SELECT COUNT(*) FROM flights");
                echo $stmt->fetchColumn();
            ?></div>
            <div class="stat-label">Рейсів</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">📋</div>
            <div class="stat-value"><?php
                $stmt = $pdo->query("SELECT COUNT(*) FROM bookings");
                echo $stmt->fetchColumn();
            ?></div>
            <div class="stat-label">Бронювань</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon">💰</div>
            <div class="stat-value"><?php
                $stmt = $pdo->query("SELECT COUNT(*) FROM payments WHERE payment_status = 'success'");
                echo $stmt->fetchColumn();
            ?></div>
            <div class="stat-label">Оплачено</div>
        </div>
    </div>
    
    <div class="admin-search-report admin-content" style="margin-bottom: 2rem;">
        <h2 class="content-title" style="margin-bottom: 1.5rem;">
            <span>🔍</span>
            <span>Пошук маршруту клієнта</span>
            <span style="color: var(--gray-text); font-size: 1rem; font-weight: normal;"><?php echo $is_report_mode ? '(Активний звіт)' : ''; ?></span>
        </h2>
        <form method="GET" action="admin.php" style="display: flex; gap: 1rem; align-items: center; flex-wrap: wrap;">
            <input type="text" name="client_query" 
                   placeholder="Введіть ім'я клієнта, email або ID..." 
                   value="<?php echo htmlspecialchars($client_query); ?>"
                   style="flex-grow: 1; min-width: 250px; padding: 0.75rem; border: 1px solid #dee2e6; border-radius: 6px; font-size: 1rem;">
            <button type="submit" class="btn btn-primary" style="padding: 0.75rem 2rem;">Знайти маршрути</button>
            <?php if ($is_report_mode): ?>
                <a href="admin.php" class="btn" style="padding: 0.75rem 1rem; background: #f0f0f0; color: #333; border-radius: 6px; text-decoration: none;">Скинути пошук</a>
            <?php endif; ?>
        </form>
    </div>
    <?php if ($is_report_mode): ?>
        <div class="admin-content" style="margin-top: 2rem;">
            <h2 class="content-title" style="margin-bottom: 1.5rem;">
                <span>📋</span>
                <span>Звіт: Маршрути для "<?php echo htmlspecialchars($client_query); ?>"</span>
                <span style="color: var(--gray-text); font-size: 1rem; font-weight: normal;">(<?php echo count($report_rows); ?> знайдено)</span>
            </h2>
            
            <?php 
                $status = checkCustomerBookingStatus($pdo, $client_query);

                if (empty($report_rows)) {
                    $message = '<h4>❗ Маршрутів не знайдено!</h4>';
                    $message .= '<p><strong>Результати внутрішньої діагностики:</strong></p>';

                    if ($status['customer_found']) {
                        $message .= '<p style="color: green; font-weight: bold;">✅ Клієнт знайдений у `customers`. ID: ' . $status['customer_id'] . '</p>';
                        
                        if ($status['booking_found']) {
                            $message .= '<p style="color: green; font-weight: bold;">✅ Клієнт має записи в таблиці `bookings`. ID бронювань: ' . implode(', ', $status['booking_ids']) . '</p>';
                            
                            if ($status['ticket_found']) {
                                $message .= '<p style="color: orange; font-weight: bold;">⚠️ **Квитки ЗНАЙДЕНО**.</p>';
                                $message .= '<p>Квитки мають посилання на рейси: **[' . (empty($status['ticket_flight_ids']) ? 'NULL/Порожні' : implode(', ', $status['ticket_flight_ids'])) . ']**.</p>';

                                if ($status['flight_found']) {
                                     $message .= '<p style="color: green; font-weight: bold;">✅ **Рейси ЗНАЙДЕНО** (в таблиці flights). </p>';
                                     $message .= '<p style="color: red; font-weight: bold;">❌ **ОСТАТОЧНА ПРОБЛЕМА:** Код використовує найагресивніші методи JOIN (TRIM/CAST). Вивід 0 означає, що **у вас є некоректні дані** у ключах `booking_id`, `flight_id` або `customer_id`, які SQL не може порівняти. </p><p><strong>Рішення:</strong> Перейдіть у вашу БД та виправте ключі (видаліть пробіли, переконайтеся, що типи даних сумісні, або створіть чистий тестовий запис). Код PHP більше не може вирішити цю проблему без коректних даних.</p>';
                                } else {
                                     $message .= '<p style="color: red; font-weight: bold;">❌ **Рейси НЕ ЗНАЙДЕНО** для жодного з `flight_id` ('. implode(', ', $status['ticket_flight_ids']) .').</p>';
                                     $message .= '<p><strong>Рішення:</strong> Переконайтеся, що значення ' . implode(', ', $status['ticket_flight_ids']) . ' дійсно існують у таблиці `flights` в колонці `flight_id`.</p>';
                                }
                            } else {
                                $message .= '<p style="color: red; font-weight: bold;">❌ **Квитки НЕ ЗНАЙДЕНО** для цих бронювань.</p>';
                                $message .= '<p><strong>Рішення:</strong> Створіть квитки для бронювань з ID: ' . implode(', ', $status['booking_ids']) . ' у таблиці `tickets`.</p>';
                            }
                            
                        } else {
                            $message .= '<p style="color: red; font-weight: bold;">❌ Клієнт НЕ має жодного запису в таблиці `bookings` (Бронювання).</p>';
                            $message .= '<p><strong>Рішення:</strong> Створіть бронювання для клієнта з ID ' . $status['customer_id'] . ' у таблиці `bookings`.</p>';
                        }
                    } else {
                        $message .= '<p style="color: red; font-weight: bold;">❌ Клієнт не знайдений у таблиці `customers`. Перевірте коректність введеного email/ID.</p>';
                    }
                    
                    echo '<div style="background: #fef2f2; border: 1px solid #fca5a5; color: #dc2626; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem;">' . $message . '</div>';
                }
            ?>
            
            <div style="overflow-x: auto; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05);">
                <table style="width: 100%; border-collapse: collapse; background: white; font-size: 0.9rem;">
                    <thead>
                        <tr style="background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); color: white;">
                            <th style="padding: 1rem; text-align: left;">Клієнт (Email)</th>
                            <th style="padding: 1rem; text-align: left;">Рейс №</th>
                            <th style="padding: 1rem; text-align: left;">Відправлення (Час)</th>
                            <th style="padding: 1rem; text-align: left;">Прибуття</th>
                            <th style="padding: 1rem; text-align: left;">Авіакомпанія</th>
                            <th style="padding: 1rem; text-align: left;">Квиток</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($report_rows)): ?>
                            <tr>
                                <td colspan="6" style="padding: 3rem; text-align: center; color: var(--gray-text);">
                                    <div style="font-size: 3rem; margin-bottom: 1rem;">📭</div>
                                    <div style="font-size: 1.1rem;">Маршрутів не знайдено за заданим критерієм.</div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($report_rows as $r): ?>
                                <tr style="border-bottom: 1px solid #f0f0f0; transition: background 0.2s;">
                                    <td style="padding: 0.875rem 1rem;">
                                        <?php echo htmlspecialchars($r['customer_first_name'] . ' ' . $r['customer_last_name']); ?>
                                        <div style="font-size: 0.8rem; color: #6c757d;"><?php echo htmlspecialchars($r['customer_email']); ?></div>
                                    </td>
                                    <td style="padding: 0.875rem 1rem; font-weight: 600;">
                                        <?php echo htmlspecialchars($r['flight_number'] ?? '—'); ?>
                                    </td>
                                    <td style="padding: 0.875rem 1rem;">
                                        <?php echo htmlspecialchars($r['departure_city'] ?? '—'); ?> 
                                        <div style="font-size: 0.8rem; color: #6c757d;"><?php echo htmlspecialchars($r['departure_time'] ?? '—'); ?></div>
                                    </td>
                                    <td style="padding: 0.875rem 1rem;">
                                        <?php echo htmlspecialchars($r['arrival_city'] ?? '—'); ?>
                                    </td>
                                    <td style="padding: 0.875rem 1rem;">
                                        <?php echo htmlspecialchars($r['airline_name'] ?? '—'); ?>
                                    </td>
                                    <td style="padding: 0.875rem 1rem;">
                                        <?php echo htmlspecialchars($r['ticket_number'] ?? '—'); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
    <?php if (!$is_report_mode): ?>
    
        <div class="admin-nav">
            <div class="admin-nav-tabs">
                <?php foreach ($allowed as $t): ?>
                    <a href="?table=<?php echo $t; ?>" class="admin-nav-tab <?php echo $table===$t ? 'active' : ''; ?>">
                        <span><?php echo $tableIcons[$t] ?? '📊'; ?></span>
                        <span><?php echo $tableNames[$t] ?? ucfirst($t); ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="admin-content">
            <div class="content-header">
                <h2 class="content-title">
                    <span><?php echo $tableIcons[$table] ?? '📊'; ?></span>
                    <span><?php echo $tableNames[$table] ?? ucfirst($table); ?></span>
                    <span style="color: var(--gray-text); font-size: 1rem; font-weight: normal;">(<?php echo count($rows); ?> записів)</span>
                </h2>
                <a href="admin_edit.php?table=<?php echo urlencode($table); ?>" class="btn btn-success">➕ Додати</a>
            </div>

            <div class="admin-panel">
                <h2 style="margin-bottom: 1.5rem; color: var(--primary-color);">📊 <?php echo ucfirst(htmlspecialchars($table)); ?></h2>

                <form method="GET" style="background: #f8f9fa; padding: 1.5rem; border-radius: 10px; margin-bottom: 2rem;">
                    <input type="hidden" name="table" value="<?php echo htmlspecialchars($table); ?>">
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; align-items: end;">
                        <?php foreach ($cols as $c): ?>
                            <div>
                                <label style="display: block; font-size: 0.85rem; font-weight: 600; color: #495057; margin-bottom: 0.25rem;">
                                    <?php echo htmlspecialchars($c['COLUMN_NAME']); ?>
                                </label>
                                <input type="text" 
                                       name="f_<?php echo htmlspecialchars($c['COLUMN_NAME']); ?>" 
                                       value="<?php echo htmlspecialchars(getGet('f_' . $c['COLUMN_NAME'], '')); ?>" 
                                       class="form-control"
                                       placeholder="Фільтр..."
                                       style="width: 100%; padding: 0.6rem; border: 1px solid #dee2e6; border-radius: 6px; font-size: 0.9rem;">
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="display: flex; gap: 1rem; margin-top: 1rem; align-items: end; flex-wrap: wrap;">
                        <div>
                            <label style="display: block; font-size: 0.85rem; font-weight: 600; color: #495057; margin-bottom: 0.25rem;">Сортувати</label>
                            <select name="sort_by" style="padding: 0.6rem; border: 1px solid #dee2e6; border-radius: 6px; font-size: 0.9rem;">
                                <option value="">-- Виберіть --</option>
                                <?php foreach ($cols as $c): ?>
                                    <option value="<?php echo htmlspecialchars($c['COLUMN_NAME']); ?>" 
                                            <?php if(getGet('sort_by','')===($c['COLUMN_NAME'])) echo 'selected'; ?>>
                                        <?php echo htmlspecialchars($c['COLUMN_NAME']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="display: block; font-size: 0.85rem; font-weight: 600; color: #495057; margin-bottom: 0.25rem;">Напрямок</label>
                            <select name="sort_dir" style="padding: 0.6rem; border: 1px solid #dee2e6; border-radius: 6px; font-size: 0.9rem;">
                                <option value="ASC">↑ За зростанням</option>
                                <option value="DESC" <?php if(getGet('sort_dir','')==='DESC') echo 'selected'; ?>>↓ За спаданням</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary" style="padding: 0.6rem 2rem;">🔍 Застосувати</button>
                    </div>
                </form>

                <div style="overflow-x: auto; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.05);">
                    <table style="width: 100%; border-collapse: collapse; background: white; font-size: 0.9rem;">
                        <thead>
                            <tr style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white;">
                                <?php foreach ($cols as $c): ?>
                                    <th style="padding: 1rem; text-align: left; font-weight: 600; white-space: nowrap;">
                                        <?php echo htmlspecialchars($c['COLUMN_NAME']); ?>
                                    </th>
                                <?php endforeach; ?>
                                <th style="padding: 1rem; text-align: center; font-weight: 600; width: 150px;">Дії</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rows)): ?>
                                <tr>
                                    <td colspan="<?php echo count($cols) + 1; ?>" style="padding: 3rem; text-align: center; color: var(--gray-text);">
                                        <div style="font-size: 3rem; margin-bottom: 1rem;">📭</div>
                                        <div style="font-size: 1.1rem;">Записів не знайдено</div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($rows as $r): ?>
                                    <tr style="border-bottom: 1px solid #f0f0f0; transition: background 0.2s;">
                                        <?php foreach ($cols as $c): ?>
                                            <td style="padding: 0.875rem 1rem; max-width: 200px; overflow: hidden; text-overflow: ellipsis;">
                                                <?php 
                                                $val = $r[$c['COLUMN_NAME']] ?? '';
                                                $colName = $c['COLUMN_NAME'];
                                                
                                                // Спеціальне форматування для координат
                                                if ($colName === 'latitude' || $colName === 'longitude') {
                                                    if ($val) {
                                                        echo '<span style="font-family: monospace; background: #e0f2fe; color: #0c4a6e; padding: 0.25rem 0.5rem; border-radius: 4px; font-weight: 600;">';
                                                        echo number_format((float)$val, 6);
                                                        echo '°</span>';
                                                    } else {
                                                        echo '<span style="color: #94a3b8;">—</span>';
                                                    }
                                                } elseif (strlen($val) > 50) {
                                                    echo '<span title="' . htmlspecialchars($val) . '">' . htmlspecialchars(substr($val, 0, 50)) . '...</span>';
                                                } else {
                                                    echo htmlspecialchars($val);
                                                }
                                                ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <?php
                                            $pk = null;
                                            foreach ($cols as $c) if ($c['COLUMN_KEY'] === 'PRI') { $pk = $c['COLUMN_NAME']; break; }
                                        ?>
                                        <td style="padding: 0.875rem 1rem; text-align: center;">
                                            <div style="display: flex; gap: 0.5rem; justify-content: center;">
                                                <?php if ($pk): ?>
                                                    <a href="admin_edit.php?table=<?php echo urlencode($table); ?>&id=<?php echo urlencode($r[$pk]); ?>" 
                                                       style="padding: 0.5rem 1rem; background: #0d6efd; color: white; text-decoration: none; border-radius: 5px; font-size: 0.85rem; transition: all 0.2s;"
                                                       onmouseover="this.style.background='#0b5ed7'"
                                                       onmouseout="this.style.background='#0d6efd'">
                                                        ✏️ Редагувати
                                                    </a>
                                                    <a href="admin_delete.php?table=<?php echo urlencode($table); ?>&id=<?php echo urlencode($r[$pk]); ?>" 
                                                       style="padding: 0.5rem 1rem; background: #dc3545; color: white; text-decoration: none; border-radius: 5px; font-size: 0.85rem; transition: all 0.2s;"
                                                       onmouseover="this.style.background='#bb2d3b'"
                                                       onmouseout="this.style.background='#dc3545'">
                                                        🗑️ Видалити
                                                    </a>
                                                <?php else: ?>
                                                    <span style="color: var(--gray-text);">—</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
    </div>

<script>
// Hover effect for table rows
document.querySelectorAll('tbody tr').forEach(row => {
    row.addEventListener('mouseenter', function() {
        this.style.backgroundColor = '#f8f9fa';
    });
    row.addEventListener('mouseleave', function() {
        this.style.backgroundColor = '';
    });
});
</script>

<?php require_once '../includes/footer.php'; ?>