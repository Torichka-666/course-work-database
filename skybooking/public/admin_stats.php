<?php
// admin_stats.php

require_once '../includes/config.php';
requireLogin();

if (!isAdmin()) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$page_title = 'Статистика - Адмін-панель';

// ----------------------------------------------------------------------
// ІНІЦІАЛІЗАЦІЯ ЗМІННИХ ТА З'ЄДНАННЯ З БД (ДІАГНОСТИКА)
// ----------------------------------------------------------------------

// ----------- ДІАГНОСТИКА ПІДКЛЮЧЕННЯ ДО БД -----------
try {
    $connectedDb = $pdo->query("SELECT DATABASE()")->fetchColumn();
    // Виводимо інформацію про підключену БД для діагностики
    // echo "<div style='background:#1a1a1a;color:#4fff4f;padding:8px;margin-bottom:10px;border-radius:5px;'>
    //         Connected DB: <b>" . htmlspecialchars($connectedDb) . "</b>
    //       </div>";
} catch (PDOException $e) {
    die("<div style='color:red;'>DB error: " . htmlspecialchars($e->getMessage()) . "</div>");
}

// ----------- ПЕРЕВІРКА КОЛОНКИ is_admin (для фільтрації клієнтів) -----------
try {
    $checkCol = $pdo->prepare("
        SELECT COUNT(*) 
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'customers'
          AND COLUMN_NAME = 'is_admin'
    ");
    $checkCol->execute();
    $hasIsAdmin = (bool)$checkCol->fetchColumn();
} catch (PDOException $e) {
    $hasIsAdmin = false;
}

if ($hasIsAdmin) {
    $customer_where = "WHERE c.is_admin = 0";
} else {
    $customer_where = ""; 
    // Виводимо попередження, якщо колонка відсутня
    // echo "<div style='background:#b30000;color:#fff;padding:8px;margin-bottom:10px;border-radius:5px;'>
    //         Увага: колонка <b>is_admin</b> не знайдена у таблиці <b>customers</b>.
    //         Запити виконуватимуться без фільтру адмінів.
    //       </div>";
}

// ----------- ІНІЦІАЛІЗАЦІЯ ЗМІННИХ ЗНАЧЕННЯМИ ЗА ЗАМОВЧУВАННЯМ -----------
// Цей крок критично важливий для усунення "Undefined variable" warnings
$totalPayments = [
    'completed_amount' => 0.00,
    'pending_amount' => 0.00,
    'failed_amount' => 0.00,
    'total_count' => 0,
];
$popularFlights = [];
$airlineStats = [];
$topRoutes = [];
$paymentStats = [];
$topCustomers = [];
$monthlyStats = [];


// ----------------------------------------------------------------------
// 1. ЗАГАЛЬНА СТАТИСТИКА ОПЛАТ ($totalPayments)
// ----------------------------------------------------------------------
// В твоїй БД колонка називається payment_status / payment_method — використовуємо їх.
// Додаємо COALESCE щоб уникнути NULL.
try {
    $stmt = $pdo->query("
        SELECT 
            COALESCE(SUM(CASE WHEN payment_status IN ('success','completed','paid') THEN amount ELSE 0 END),0) AS completed_amount,
            COALESCE(SUM(CASE WHEN payment_status IN ('pending') THEN amount ELSE 0 END),0) AS pending_amount,
            COALESCE(SUM(CASE WHEN payment_status IN ('failed','error') THEN amount ELSE 0 END),0) AS failed_amount,
            COALESCE(COUNT(payment_id),0) AS total_count
        FROM payments
    ");
    $paymentData = $stmt->fetch(PDO::FETCH_ASSOC);

    // Оновлюємо $totalPayments лише якщо дані отримані
    if ($paymentData) {
        $totalPayments = $paymentData;
    }
} catch (PDOException $e) {
    // Логуємо помилку для діагностики
    error_log("Total payments query error: " . $e->getMessage());
    // залишаємо значення за замовчуванням
    $totalPayments = [
        'completed_amount' => 0.00,
        'pending_amount' => 0.00,
        'failed_amount' => 0.00,
        'total_count' => 0,
    ];
}


// ----------------------------------------------------------------------
// 2. ТОП 10 НАЙПОПУЛЯРНІШИХ РЕЙСІВ ($popularFlights)
// ----------------------------------------------------------------------
// Змінено JOIN'и: рахунок квитків через tickets (t.flight_id), bookings через t.booking_id.
// Використовуємо COALESCE для сум.
try {
    $stmt = $pdo->query("
        SELECT
            f.flight_id,
            f.flight_number,
            a.name AS airline_name,
            dep_ap.city AS departure_city,
            arr_ap.city AS arrival_city,
            dep_ap.iata_code AS departure_code,
            arr_ap.iata_code AS arrival_code,
            COALESCE(COUNT(DISTINCT t.booking_id),0) AS booking_count,
            COALESCE(COUNT(t.ticket_id),0) AS ticket_count,
            COALESCE(SUM(p.amount),0) AS total_revenue
        FROM flights f
        LEFT JOIN airlines a ON f.airline_id = a.airline_id
        LEFT JOIN airports dep_ap ON f.departure_airport_id = dep_ap.airport_id
        LEFT JOIN airports arr_ap ON f.arrival_airport_id = arr_ap.airport_id
        LEFT JOIN tickets t ON t.flight_id = f.flight_id
        LEFT JOIN bookings b ON b.booking_id = t.booking_id
        LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.payment_status IN ('success','completed','paid')
        GROUP BY f.flight_id
        ORDER BY ticket_count DESC, total_revenue DESC
        LIMIT 10
    ");
    $popularFlights = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Popular flights query error: " . $e->getMessage());
    $popularFlights = [];
}


// ----------------------------------------------------------------------
// 3. ТОП АВІАКОМПАНІЇ ЗА ДОХОДОМ ($airlineStats)
// ----------------------------------------------------------------------
try {
    $stmt = $pdo->query("
        SELECT
            al.airline_id,
            al.name AS airline_name,
            al.iata_code,
            COALESCE(COUNT(DISTINCT f.flight_id),0) AS flights_count,
            COALESCE(COUNT(DISTINCT t.booking_id),0) AS bookings_count,
            COALESCE(SUM(p.amount),0) AS total_revenue
        FROM airlines al
        LEFT JOIN flights f ON f.airline_id = al.airline_id
        LEFT JOIN tickets t ON t.flight_id = f.flight_id
        LEFT JOIN bookings b ON b.booking_id = t.booking_id
        LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.payment_status IN ('success','completed','paid')
        GROUP BY al.airline_id
        ORDER BY total_revenue DESC
        LIMIT 10
    ");
    $airlineStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Airline stats query error: " . $e->getMessage());
    $airlineStats = [];
}


// ----------------------------------------------------------------------
// 4. НАЙПОПУЛЯРНІШІ МАРШРУТИ ($topRoutes)
// ----------------------------------------------------------------------
try {
    $stmt = $pdo->query("
        SELECT
            CONCAT(dep_ap.city, ' (', dep_ap.iata_code, ') → ', arr_ap.city, ' (', arr_ap.iata_code, ')') AS route,
            COALESCE(COUNT(DISTINCT t.booking_id),0) AS bookings,
            COALESCE(COUNT(t.ticket_id),0) AS tickets,
            COALESCE(SUM(p.amount),0) AS revenue
        FROM flights f
        LEFT JOIN airports dep_ap ON f.departure_airport_id = dep_ap.airport_id
        LEFT JOIN airports arr_ap ON f.arrival_airport_id = arr_ap.airport_id
        LEFT JOIN tickets t ON t.flight_id = f.flight_id
        LEFT JOIN bookings b ON b.booking_id = t.booking_id
        LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.payment_status IN ('success','completed','paid')
        GROUP BY f.departure_airport_id, f.arrival_airport_id
        ORDER BY bookings DESC, revenue DESC
        LIMIT 10
    ");
    $topRoutes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Top routes query error: " . $e->getMessage());
    $topRoutes = [];
}


// ----------------------------------------------------------------------
// 5. СТАТИСТИКА ОПЛАТ ($paymentStats)
// ----------------------------------------------------------------------
try {
    $stmt = $pdo->query("
        SELECT 
            COALESCE(payment_status,'unknown') AS payment_status,
            COALESCE(payment_method,'unknown') AS payment_method,
            COALESCE(COUNT(payment_id),0) AS count,
            COALESCE(SUM(amount),0) AS total_amount,
            COALESCE(AVG(amount),0) AS avg_amount
        FROM payments
        GROUP BY payment_status, payment_method
        ORDER BY payment_status, total_amount DESC
    ");
    $paymentStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Payment stats query error: " . $e->getMessage());
    $paymentStats = [];
}


// ----------------------------------------------------------------------
// 6. ТОП 10 НАЙАКТИВНІШИХ КЛІЄНТІВ ($topCustomers)
// ----------------------------------------------------------------------
try {
    $stmt = $pdo->query("
        SELECT 
            c.customer_id,
            CONCAT(c.first_name, ' ', c.last_name) AS full_name,
            c.email,
            COALESCE(COUNT(DISTINCT b.booking_id),0) as bookings_count,
            COALESCE(COUNT(t.ticket_id),0) as tickets_count,
            COALESCE(SUM(p.amount),0) AS total_spent
        FROM customers c
        LEFT JOIN bookings b ON b.customer_id = c.customer_id
        LEFT JOIN tickets t ON t.booking_id = b.booking_id
        LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.payment_status IN ('success','completed','paid')
        {$customer_where}
        GROUP BY c.customer_id
        ORDER BY total_spent DESC, tickets_count DESC
        LIMIT 10
    ");
    $topCustomers = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Top customers query error: " . $e->getMessage());
    $topCustomers = [];
}


// ----------------------------------------------------------------------
// 7. СТАТИСТИКА ПО МІСЯЦЯХ ($monthlyStats)
// ----------------------------------------------------------------------
// Використовуємо функцію DATE_FORMAT для групування по місяцях
try {
    $stmt = $pdo->query("
        SELECT
            DATE_FORMAT(b.created_at, '%Y-%m') AS month,
            COALESCE(COUNT(DISTINCT b.booking_id),0) AS bookings,
            COALESCE(COUNT(t.ticket_id),0) AS tickets,
            COALESCE(SUM(p.amount),0) AS revenue
        FROM bookings b
        LEFT JOIN tickets t ON t.booking_id = b.booking_id
        LEFT JOIN payments p ON p.booking_id = b.booking_id AND p.payment_status IN ('success','completed','paid')
        GROUP BY month
        ORDER BY month DESC
        LIMIT 6
    ");
    $monthlyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Monthly stats query error: " . $e->getMessage());
    $monthlyStats = [];
}

// ----------------------------------------------------------------------
// КІНЕЦЬ PHP-БЛОКУ
// ----------------------------------------------------------------------
?>
<style>
/* ... ВАШ СТИЛЬ CSS ЗАЛИШАЄТЬСЯ НЕЗМІННИМ ... */
.stats-container {
    max-width: 1400px;
    margin: 2rem auto;
    padding: 0 1.5rem;
}
.stats-header {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 2rem;
    border-radius: 12px;
    margin-bottom: 2rem;
    box-shadow: 0 10px 40px rgba(102, 126, 234, 0.3);
}
.stats-header h1 {
    font-size: 2.5rem;
    margin-bottom: 0.5rem;
    display: flex;
    align-items: center;
    gap: 1rem;
}
.stats-nav {
    margin-top: 1rem;
    display: flex;
    gap: 1rem;
}
.stats-nav a {
    background: rgba(255, 255, 255, 0.2);
    color: white;
    padding: 0.5rem 1rem;
    border-radius: 6px;
    text-decoration: none;
    transition: all 0.3s;
}
.stats-nav a:hover {
    background: rgba(255, 255, 255, 0.3);
}
.summary-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 1.5rem;
    margin-bottom: 2rem;
}
.summary-card {
    background: white;
    padding: 1.5rem;
    border-radius: 10px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.1);
    border-left: 4px solid;
}
.summary-card.success { border-left-color: #10b981; }
.summary-card.warning { border-left-color: #f59e0b; }
.summary-card.danger { border-left-color: #ef4444; }
.summary-card.info { border-left-color: #3b82f6; }
.summary-card h3 {
    font-size: 0.9rem;
    color: #64748b;
    margin-bottom: 0.5rem;
}
.summary-card .value {
    font-size: 2rem;
    font-weight: bold;
    color: #1e293b;
}
.summary-card .subtext {
    font-size: 0.85rem;
    color: #94a3b8;
    margin-top: 0.5rem;
}
.stats-section {
    background: white;
    padding: 2rem;
    border-radius: 12px;
    box-shadow: 0 2px 15px rgba(0,0,0,0.08);
    margin-bottom: 2rem;
}
.stats-section h2 {
    font-size: 1.5rem;
    margin-bottom: 1.5rem;
    color: #1e293b;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.stats-table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 1rem;
}
.stats-table th {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    padding: 1rem;
    text-align: left;
    font-weight: 600;
    font-size: 0.9rem;
}
.stats-table th:first-child {
    border-top-left-radius: 8px;
}
.stats-table th:last-child {
    border-top-right-radius: 8px;
}
.stats-table td {
    padding: 1rem;
    border-bottom: 1px solid #e2e8f0;
}
.stats-table tr:hover {
    background: #f8fafc;
}
.stats-table .rank {
    width: 40px;
    text-align: center;
    font-weight: bold;
    color: #667eea;
}
.stats-table .medal {
    font-size: 1.3rem;
}
.badge {
    display: inline-block;
    padding: 0.25rem 0.75rem;
    border-radius: 12px;
    font-size: 0.85rem;
    font-weight: 600;
}
.badge.completed { background: #d1fae5; color: #065f46; }
.badge.pending { background: #fef3c7; color: #92400e; }
.badge.failed { background: #fee2e2; color: #991b1b; }
.badge.card { background: #dbeafe; color: #1e40af; }
.badge.cash { background: #e0e7ff; color: #3730a3; }
.money {
    font-weight: 600;
    color: #059669;
}
.grid-2 {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(500px, 1fr));
    gap: 2rem;
}
@media (max-width: 1100px) {
    .grid-2 {
        grid-template-columns: 1fr;
    }
}
.no-data {
    text-align: center;
    padding: 3rem;
    color: #94a3b8;
    font-size: 1.1rem;
}
</style>

<div class="stats-container">
    <div class="stats-header">
        <h1>📊 Статистика та аналітика</h1>
        <p>Детальна інформація про бронювання, рейси, оплати та клієнтів</p>
        <div class="stats-nav">
            <a href="<?php echo BASE_URL; ?>/admin.php">← Назад до панелі</a>
        </div>
    </div>

    <div class="summary-cards">
        <div class="summary-card success">
            <h3>✅ Успішні оплати</h3>
            <div class="value"><?php echo number_format($totalPayments['completed_amount'], 2, '.', ' '); ?> ₴</div>
            <div class="subtext">Підтверджені платежі</div>
        </div>
        <div class="summary-card warning">
            <h3>⏳ Очікують оплати</h3>
            <div class="value"><?php echo number_format($totalPayments['pending_amount'], 2, '.', ' '); ?> ₴</div>
            <div class="subtext">В процесі обробки</div>
        </div>
        <div class="summary-card danger">
            <h3>❌ Відхилені оплати</h3>
            <div class="value"><?php echo number_format($totalPayments['failed_amount'], 2, '.', ' '); ?> ₴</div>
            <div class="subtext">Неуспішні транзакції</div>
        </div>
        <div class="summary-card info">
            <h3>💳 Всього транзакцій</h3>
            <div class="value"><?php echo number_format($totalPayments['total_count']); ?></div>
            <div class="subtext">Загальна кількість</div>
        </div>
    </div>

    <div class="grid-2">
        <div class="stats-section">
            <h2>✈️ Топ 10 найпопулярніших рейсів</h2>
            <?php if (!empty($popularFlights)): ?>
            <table class="stats-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Рейс</th>
                        <th>Маршрут</th>
                        <th>Бронювань</th>
                        <th>Квитків</th>
                        <th>Дохід</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($popularFlights as $i => $flight): ?>
                    <tr>
                        <td class="rank">
                            <?php 
                            if ($i == 0) echo '<span class="medal">🥇</span>';
                            elseif ($i == 1) echo '<span class="medal">🥈</span>';
                            elseif ($i == 2) echo '<span class="medal">🥉</span>';
                            else echo $i + 1;
                            ?>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($flight['flight_number']); ?></strong><br>
                            <small style="color: #64748b;"><?php echo htmlspecialchars($flight['airline_name']); ?></small>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($flight['departure_city'] . ' (' . $flight['departure_code'] . ')'); ?><br>
                            <small style="color: #64748b;">→ <?php echo htmlspecialchars($flight['arrival_city'] . ' (' . $flight['arrival_code'] . ')'); ?></small>
                        </td>
                        <td><?php echo (int)$flight['booking_count']; ?></td>
                        <td><?php echo (int)$flight['ticket_count']; ?></td>
                        <td class="money"><?php echo number_format((float)$flight['total_revenue'], 2, '.', ' '); ?> ₴</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="no-data">📭 Немає даних про бронювання</div>
            <?php endif; ?>
        </div>

        <div class="stats-section">
            <h2>🛫 Топ авіакомпанії за доходом</h2>
            <?php if (!empty($airlineStats)): ?>
            <table class="stats-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Авіакомпанія</th>
                        <th>Рейсів</th>
                        <th>Бронювань</th>
                        <th>Дохід</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($airlineStats as $i => $airline): ?>
                    <tr>
                        <td class="rank">
                            <?php 
                            if ($i == 0) echo '<span class="medal">🥇</span>';
                            elseif ($i == 1) echo '<span class="medal">🥈</span>';
                            elseif ($i == 2) echo '<span class="medal">🥉</span>';
                            else echo $i + 1;
                            ?>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($airline['airline_name']); ?></strong><br>
                            <small style="color: #64748b;"><?php echo htmlspecialchars($airline['iata_code']); ?></small>
                        </td>
                        <td><?php echo (int)$airline['flights_count']; ?></td>
                        <td><?php echo (int)$airline['bookings_count']; ?></td>
                        <td class="money"><?php echo number_format((float)$airline['total_revenue'], 2, '.', ' '); ?> ₴</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="no-data">📭 Немає даних про авіакомпанії</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="stats-section">
        <h2>🗺️ Найпопулярніші маршрути</h2>
        <?php if (!empty($topRoutes)): ?>
        <table class="stats-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Маршрут</th>
                    <th>Бронювань</th>
                    <th>Квитків продано</th>
                    <th>Загальний дохід</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($topRoutes as $i => $route): ?>
                <tr>
                    <td class="rank">
                        <?php 
                        if ($i == 0) echo '<span class="medal">🥇</span>';
                        elseif ($i == 1) echo '<span class="medal">🥈</span>';
                        elseif ($i == 2) echo '<span class="medal">🥉</span>';
                        else echo $i + 1;
                        ?>
                    </td>
                    <td><strong><?php echo htmlspecialchars($route['route']); ?></strong></td>
                    <td><?php echo (int)$route['bookings']; ?></td>
                    <td><?php echo (int)$route['tickets']; ?></td>
                    <td class="money"><?php echo number_format((float)$route['revenue'], 2, '.', ' '); ?> ₴</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="no-data">📭 Немає даних про маршрути</div>
        <?php endif; ?>
    </div>

    <div class="grid-2">
        <div class="stats-section">
            <h2>💳 Статистика оплат</h2>
            <?php if (!empty($paymentStats)): ?>
            <table class="stats-table">
                <thead>
                    <tr>
                        <th>Статус</th>
                        <th>Метод</th>
                        <th>Кількість</th>
                        <th>Сума</th>
                        <th>Середня</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($paymentStats as $stat): ?>
                    <tr>
                        <td>
                            <?php 
                            $statuses = [
                                'completed' => '<span class="badge completed">✓ Оплачено</span>',
                                'pending' => '<span class="badge pending">⏳ Очікує</span>',
                                'failed' => '<span class="badge failed">✗ Відхилено</span>'
                            ];
                            echo $statuses[$stat['payment_status']] ?? htmlspecialchars($stat['payment_status']);
                            ?>
                        </td>
                        <td>
                            <?php 
                            $methods = [
                                'card' => '<span class="badge card">💳 Картка</span>',
                                'cash' => '<span class="badge cash">💵 Готівка</span>'
                            ];
                            echo $methods[$stat['payment_method']] ?? htmlspecialchars($stat['payment_method']);
                            ?>
                        </td>
                        <td><?php echo (int)$stat['count']; ?></td>
                        <td class="money"><?php echo number_format((float)$stat['total_amount'], 2, '.', ' '); ?> ₴</td>
                        <td><?php echo number_format((float)$stat['avg_amount'], 2, '.', ' '); ?> ₴</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="no-data">📭 Немає даних про оплати</div>
            <?php endif; ?>
        </div>

        <div class="stats-section">
            <h2>👥 Топ 10 найактивніших клієнтів</h2>
            <?php if (!empty($topCustomers)): ?>
            <table class="stats-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Клієнт</th>
                        <th>Бронювань</th>
                        <th>Квитків</th>
                        <th>Витрачено</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($topCustomers as $i => $customer): ?>
                    <tr>
                        <td class="rank">
                            <?php 
                            if ($i == 0) echo '<span class="medal">🥇</span>';
                            elseif ($i == 1) echo '<span class="medal">🥈</span>';
                            elseif ($i == 2) echo '<span class="medal">🥉</span>';
                            else echo $i + 1;
                            ?>
                        </td>
                        <td>
                            <strong><?php echo htmlspecialchars($customer['full_name']); ?></strong><br>
                            <small style="color: #64748b;"><?php echo htmlspecialchars($customer['email']); ?></small>
                        </td>
                        <td><?php echo (int)$customer['bookings_count']; ?></td>
                        <td><?php echo (int)$customer['tickets_count']; ?></td>
                        <td class="money"><?php echo number_format((float)$customer['total_spent'], 2, '.', ' '); ?> ₴</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
            <div class="no-data">📭 Немає даних про клієнтів</div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($monthlyStats)): ?>
    <div class="stats-section">
        <h2>📈 Статистика за останні місяці</h2>
        <table class="stats-table">
            <thead>
                <tr>
                    <th>Місяць</th>
                    <th>Бронювань</th>
                    <th>Квитків продано</th>
                    <th>Дохід</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($monthlyStats as $stat): ?>
                <tr>
                    <td><strong><?php echo date('F Y', strtotime($stat['month'] . '-01')); ?></strong></td>
                    <td><?php echo (int)$stat['bookings']; ?></td>
                    <td><?php echo (int)$stat['tickets']; ?></td>
                    <td class="money"><?php echo number_format((float)$stat['revenue'], 2, '.', ' '); ?> ₴</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php require_once '../includes/footer.php'; ?>
