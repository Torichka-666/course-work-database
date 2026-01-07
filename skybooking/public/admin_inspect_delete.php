<?php
// admin_inspect_delete.php
require_once '../includes/config.php';
requireLogin();
if (!isAdmin()) { header('Location: ' . BASE_URL . '/index.php'); exit; }

// Настройки: дозволені таблиці
$allowed = ['customers','flights','bookings','tickets','airports','airlines','passengers','payments'];

// Отримуємо table та id (якщо передано)
$table = getGet('table', '');
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if (!$table || !in_array($table, $allowed)) {
    header('Location: admin.php'); exit;
}

// Отримати колонки і первинний ключ з information_schema (безпечніше — джерело істини)
$stmt = $pdo->prepare("
    SELECT COLUMN_NAME, COLUMN_KEY 
    FROM INFORMATION_SCHEMA.COLUMNS 
    WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
    ORDER BY ORDINAL_POSITION
");
$stmt->execute([DB_NAME, $table]);
$cols_info = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$cols_info) { header('Location: admin.php?table=' . urlencode($table)); exit; }

$columns = array_column($cols_info, 'COLUMN_NAME');
$pk = null;
foreach ($cols_info as $c) {
    if ($c['COLUMN_KEY'] === 'PRI') { $pk = $c['COLUMN_NAME']; break; }
}
if (!$pk) { header('Location: admin.php?table=' . urlencode($table)); exit; }

// Завантажити поточний запис (якщо id передано)
$record = null;
if ($id) {
    $stmt = $pdo->prepare("SELECT * FROM `$table` WHERE `$pk` = ? LIMIT 1");
    $stmt->execute([$id]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Підготовка змінних для UI/повідомлень
$error = '';
$success = '';
$foundRows = [];         // масив знайдених рядків при пошуку max/min
$search_column = '';
$search_mode = '';       // 'max' або 'min'
$matched_value = null;   // значення max/min для обробки видалення всіх

// CSRF перевірка та обробка POST дій
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
        $error = 'Невірний CSRF токен.';
    } else {
        // 1) Видалення конкретного рядка за PK (стандарт)
        if (isset($_POST['delete_id']) && intval($_POST['delete_id']) > 0) {
            $delId = intval($_POST['delete_id']);
            try {
                $stmt = $pdo->prepare("DELETE FROM `$table` WHERE `$pk` = ? LIMIT 1");
                $stmt->execute([$delId]);
                $success = 'Запис успішно видалено.';
                // оновити $record якщо він був тим самим
                if ($record && $record[$pk] == $delId) $record = null;
            } catch (Exception $e) {
                $error = 'Помилка при видаленні: ' . htmlspecialchars($e->getMessage());
            }
        }

        // 2) Пошук max/min по колонці
        elseif (isset($_POST['search_column']) && isset($_POST['search_mode'])) {
            $col = $_POST['search_column'];
            $mode = $_POST['search_mode'] === 'min' ? 'min' : 'max';
            // Валідація: переконаємось, що $col є в $columns
            if (!in_array($col, $columns, true)) {
                $error = 'Обрано недопустиму колонку.';
            } else {
                // Побудова агрегатного виразу (без параметрів для імені колонки — бо валідували)
                $agg = $mode === 'max' ? "MAX(`$col`)" : "MIN(`$col`)";
                try {
                    // Отримати саме значення MAX/MIN
                    $q = "SELECT ($agg) AS aggval FROM `$table`";
                    $stmt = $pdo->query($q);
                    $aggVal = $stmt->fetchColumn();
                    if ($aggVal === null) {
                        $error = 'Таблиця порожня або колонка не має значень.';
                    } else {
                        // Тепер знайти всі рядки з цим значенням (щоб показати їх)
                        $stmt2 = $pdo->prepare("SELECT * FROM `$table` WHERE `$col` = ?"); // value як параметр
                        $stmt2->execute([$aggVal]);
                        $foundRows = $stmt2->fetchAll(PDO::FETCH_ASSOC);
                        $search_column = $col;
                        $search_mode = $mode;
                        $matched_value = $aggVal;
                        if (!$foundRows) $error = 'Рядків з цим значенням не знайдено.';
                    }
                } catch (Exception $e) {
                    $error = 'Помилка під час пошуку: ' . htmlspecialchars($e->getMessage());
                }
            }
        }

        // 3) Видалити всі знайдені рядки з тим самим значенням (bulk)
        elseif (isset($_POST['delete_all_match']) && isset($_POST['match_column']) && isset($_POST['match_value'])) {
            $col = $_POST['match_column'];
            $val = $_POST['match_value'];
            if (!in_array($col, $columns, true)) {
                $error = 'Неправильна колонка для видалення.';
            } else {
                try {
                    // Видалити всі рядки, де колонка = значення
                    $stmt = $pdo->prepare("DELETE FROM `$table` WHERE `$col` = ?");
                    $stmt->execute([$val]);
                    $success = 'Усі рядки з відповідним значенням успішно видалено.';
                } catch (Exception $e) {
                    $error = 'Помилка при масовому видаленні: ' . htmlspecialchars($e->getMessage());
                }
            }
        }
    }
}

// Людські назви таблиць (як у тебе)
$tableNames = [
    'customers' => 'Клієнти',
    'passengers' => 'Пасажири',
    'flights' => 'Рейси',
    'airports' => 'Аеропорти',
    'airlines' => 'Авіакомпанії',
    'bookings' => 'Бронювання',
    'tickets' => 'Квитки',
    'payments' => 'Платежі'
];

$page_title = 'Інспекція / Видалення - SkyBooking';
require_once '../includes/header.php';
?>

<h1><?php echo htmlspecialchars($tableNames[$table] ?? $table); ?> — Інспекція та видалення</h1>

<?php if ($error): ?>
    <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
<?php endif; ?>
<?php if ($success): ?>
    <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>

<!-- Поточний запис (якщо id задано) -->
<?php if ($record): ?>
    <h2>Поточний запис (<?php echo htmlspecialchars($pk . ' = ' . $record[$pk]); ?>)</h2>
    <table class="table table-sm">
        <thead><tr>
            <?php foreach ($record as $col => $val): ?><th><?php echo htmlspecialchars($col); ?></th><?php endforeach; ?>
        </tr></thead>
        <tbody><tr>
            <?php foreach ($record as $col => $val): ?><td><?php echo htmlspecialchars($val); ?></td><?php endforeach; ?>
        </tr></tbody>
    </table>

    <form method="post" onsubmit="return confirm('Ви впевнені, що хочете видалити цей запис?');" style="display:inline-block;">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
        <input type="hidden" name="delete_id" value="<?php echo intval($record[$pk]); ?>">
        <button class="btn btn-danger">Видалити цей запис</button>
    </form>
<?php endif; ?>

<hr>

<!-- Форма вибору колонки для пошуку min/max -->
<h3>Знайти найбільше / найменше значення в таблиці</h3>
<form method="post" class="form-inline" style="margin-bottom:10px;">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
    <label>Колонка:&nbsp;
        <select name="search_column" required>
            <?php foreach ($columns as $c): ?>
                <option value="<?php echo htmlspecialchars($c); ?>" <?php echo ($c === $search_column) ? 'selected' : ''; ?>><?php echo htmlspecialchars($c); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    &nbsp;
    <button class="btn btn-outline-primary" name="search_mode" value="max" type="submit">Показати максимум</button>
    <button class="btn btn-outline-primary" name="search_mode" value="min" type="submit">Показати мінімум</button>
</form>

<?php if ($foundRows): ?>
    <h4>Результат: <?php echo strtoupper(htmlspecialchars($search_mode)); ?> значення в колонці "<?php echo htmlspecialchars($search_column); ?>" — <?php echo htmlspecialchars($matched_value); ?></h4>

    <table class="table table-bordered">
        <thead><tr>
            <?php foreach (array_keys($foundRows[0]) as $col): ?><th><?php echo htmlspecialchars($col); ?></th><?php endforeach; ?>
            <th>Дії</th>
        </tr></thead>
        <tbody>
            <?php foreach ($foundRows as $r): ?>
                <tr>
                    <?php foreach ($r as $col => $val): ?><td><?php echo htmlspecialchars($val); ?></td><?php endforeach; ?>
                    <td>
                        <form method="post" style="display:inline-block;" onsubmit="return confirm('Видалити цей запис?');">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                            <input type="hidden" name="delete_id" value="<?php echo intval($r[$pk]); ?>">
                            <button class="btn btn-sm btn-danger">Видалити цей рядок</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- Кнопка видалити всі рядки з цим значенням -->
    <form method="post" onsubmit="return confirm('Видалити ВСІ рядки з цим значенням?');">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
        <input type="hidden" name="delete_all_match" value="1">
        <input type="hidden" name="match_column" value="<?php echo htmlspecialchars($search_column); ?>">
        <input type="hidden" name="match_value" value="<?php echo htmlspecialchars($matched_value); ?>">
        <button class="btn btn-warning">Видалити всі рядки з цим значенням (<?php echo count($foundRows); ?>)</button>
    </form>
<?php endif; ?>

<hr>
<p>Поради:</p>
<ul>
    <li>Якщо хочеш, щоб при натисканні "Показати максимум" виводилося лише <strong>одне</strong> (наприклад, перший за PK), можу змінити на SELECT ... LIMIT 1.</li>
    <li>Якщо потрібно підсвітити колонку як числову/дату — можу додати валідацію типів і показати повідомлення (наприклад, для дат/float).</li>
</ul>

<?php require_once '../includes/footer.php'; ?>
