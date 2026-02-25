<?php
// ============================================================
//  API BACKEND — Visualiseur de base de données
//  Actions : tables | columns | rows | update | insert | delete
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/config.php';

// ---------- Connexion PDO ----------
function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    return $pdo;
}

// ---------- Helpers ----------
function jsonOk(mixed $data): never {
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function jsonError(string $msg, int $code = 400): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function requireWritable(): void {
    if (READ_ONLY) jsonError('Mode lecture seule activé.', 403);
}

// Vérifie qu'un identifiant SQL est valide (lettres, chiffres, _, pas de SQL injection)
function validIdentifier(string $name): bool {
    return preg_match('/^[a-zA-Z_][a-zA-Z0-9_$]*$/', $name) === 1;
}

function quoteIdentifier(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

function getAllowedTables(PDO $db): array {
    $stmt = $db->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $excluded = array_map('strtolower', EXCLUDED_TABLES);
    return array_values(array_filter($tables, fn($t) => !in_array(strtolower($t), $excluded)));
}

function isTableAllowed(PDO $db, string $table): bool {
    $allowed = getAllowedTables($db);
    return in_array($table, $allowed, true);
}

// ---------- Actions ----------

function actionTables(): void {
    $db = getDB();
    $tables = getAllowedTables($db);

    // Récupère le nombre de lignes approximatif par table (information_schema)
    $placeholders = implode(',', array_fill(0, count($tables), '?'));
    $stmt = $db->prepare(
        "SELECT table_name, table_rows, data_length + index_length AS size_bytes
         FROM information_schema.tables
         WHERE table_schema = DATABASE()
           AND table_name IN ($placeholders)
         ORDER BY table_name"
    );
    $stmt->execute($tables);
    $info = [];
    foreach ($stmt->fetchAll() as $row) {
        $info[$row['table_name']] = [
            'rows'  => (int)$row['table_rows'],
            'size'  => (int)$row['size_bytes'],
        ];
    }

    $result = array_map(fn($t) => [
        'name'  => $t,
        'rows'  => $info[$t]['rows']  ?? 0,
        'size'  => $info[$t]['size']  ?? 0,
    ], $tables);

    jsonOk($result);
}

function actionColumns(string $table): void {
    $db = getDB();
    if (!isTableAllowed($db, $table)) jsonError('Table non autorisée.', 403);

    $stmt = $db->prepare("SHOW FULL COLUMNS FROM " . quoteIdentifier($table));
    $stmt->execute();
    $columns = $stmt->fetchAll();

    // Détecte la clé primaire
    $pk = [];
    foreach ($columns as $col) {
        if ($col['Key'] === 'PRI') $pk[] = $col['Field'];
    }

    jsonOk(['columns' => $columns, 'primary_key' => $pk]);
}

function actionRows(string $table): void {
    $db     = getDB();
    if (!isTableAllowed($db, $table)) jsonError('Table non autorisée.', 403);

    $page     = max(1, (int)($_GET['page']     ?? 1));
    $pageSize = min(MAX_PAGE_SIZE, max(1, (int)($_GET['page_size'] ?? DEFAULT_PAGE_SIZE)));
    $offset   = ($page - 1) * $pageSize;
    $search   = trim($_GET['search'] ?? '');
    $orderCol = $_GET['order_col'] ?? '';
    $orderDir = strtoupper($_GET['order_dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';

    // Récupère les colonnes pour construire le WHERE
    $colStmt = $db->prepare("SHOW COLUMNS FROM " . quoteIdentifier($table));
    $colStmt->execute();
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN); // liste des noms

    // Filtres par colonne (col_filter[colName]=value)
    $colFilters = $_GET['col_filter'] ?? [];
    if (!is_array($colFilters)) $colFilters = [];

    // Construction du WHERE
    $conditions = [];
    $params     = [];

    // Recherche globale sur toutes les colonnes texte
    if ($search !== '') {
        $searchConds = [];
        foreach ($columns as $col) {
            $searchConds[] = quoteIdentifier($col) . ' LIKE ?';
            $params[]      = '%' . $search . '%';
        }
        if ($searchConds) $conditions[] = '(' . implode(' OR ', $searchConds) . ')';
    }

    // Filtres par colonne
    foreach ($colFilters as $colName => $value) {
        if (!validIdentifier($colName) || !in_array($colName, $columns, true)) continue;
        $value = trim($value);
        if ($value === '') continue;

        // Support des opérateurs : >, <, >=, <=, !=, LIKE (%)
        if (preg_match('/^(>=|<=|!=|>|<)\s*(.+)$/', $value, $m)) {
            $conditions[] = quoteIdentifier($colName) . ' ' . $m[1] . ' ?';
            $params[]     = $m[2];
        } elseif (str_contains($value, '%')) {
            $conditions[] = quoteIdentifier($colName) . ' LIKE ?';
            $params[]     = $value;
        } else {
            $conditions[] = quoteIdentifier($colName) . ' LIKE ?';
            $params[]     = '%' . $value . '%';
        }
    }

    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    // Compte total avec filtres (pour la pagination)
    $countSql  = "SELECT COUNT(*) FROM " . quoteIdentifier($table) . " $where";
    $countStmt = $db->prepare($countSql);
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    // ORDER BY
    $orderSql = '';
    if ($orderCol !== '' && in_array($orderCol, $columns, true)) {
        $orderSql = 'ORDER BY ' . quoteIdentifier($orderCol) . ' ' . $orderDir;
    }

    // Données paginées
    $dataSql  = "SELECT * FROM " . quoteIdentifier($table) . " $where $orderSql LIMIT ? OFFSET ?";
    $dataStmt = $db->prepare($dataSql);
    $dataStmt->execute(array_merge($params, [$pageSize, $offset]));
    $rows = $dataStmt->fetchAll();

    jsonOk([
        'rows'       => $rows,
        'total'      => $total,
        'page'       => $page,
        'page_size'  => $pageSize,
        'pages'      => (int)ceil($total / $pageSize),
    ]);
}

function actionUpdate(string $table): void {
    requireWritable();
    $db = getDB();
    if (!isTableAllowed($db, $table)) jsonError('Table non autorisée.', 403);

    $body = json_decode(file_get_contents('php://input'), true);
    if (!isset($body['pk'], $body['field'], $body['value'])) {
        jsonError('Paramètres manquants : pk, field, value.');
    }

    $pkMap = $body['pk'];   // ['id' => 42]
    $field = $body['field'];
    $value = $body['value'];

    if (!is_array($pkMap) || empty($pkMap)) jsonError('Clé primaire invalide.');
    if (!validIdentifier($field)) jsonError('Nom de colonne invalide.');

    // Vérifie que les colonnes PK et la colonne cible existent
    $colStmt = $db->prepare("SHOW COLUMNS FROM " . quoteIdentifier($table));
    $colStmt->execute();
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach (array_keys($pkMap) as $pkCol) {
        if (!in_array($pkCol, $columns, true)) jsonError("Colonne PK inconnue : $pkCol");
    }
    if (!in_array($field, $columns, true)) jsonError("Colonne inconnue : $field");

    // Construction de la requête UPDATE
    $setClauses = [quoteIdentifier($field) . ' = ?'];
    $params     = [$value];

    $whereClauses = [];
    foreach ($pkMap as $pkCol => $pkVal) {
        $whereClauses[] = quoteIdentifier($pkCol) . ' = ?';
        $params[]       = $pkVal;
    }

    $sql  = "UPDATE " . quoteIdentifier($table) . " SET " . implode(', ', $setClauses)
          . " WHERE " . implode(' AND ', $whereClauses);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    jsonOk(['affected' => $stmt->rowCount()]);
}

function actionInsert(string $table): void {
    requireWritable();
    $db = getDB();
    if (!isTableAllowed($db, $table)) jsonError('Table non autorisée.', 403);

    $body = json_decode(file_get_contents('php://input'), true);
    if (!isset($body['row']) || !is_array($body['row'])) jsonError('Paramètre row manquant.');

    $row = $body['row'];

    $colStmt = $db->prepare("SHOW COLUMNS FROM " . quoteIdentifier($table));
    $colStmt->execute();
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $fields = [];
    $values = [];
    foreach ($row as $col => $val) {
        if (!in_array($col, $columns, true)) continue;
        $fields[] = quoteIdentifier($col);
        $values[] = $val;
    }

    if (empty($fields)) jsonError('Aucune colonne valide fournie.');

    $placeholders = implode(',', array_fill(0, count($fields), '?'));
    $sql = "INSERT INTO " . quoteIdentifier($table) . " (" . implode(',', $fields) . ") VALUES ($placeholders)";
    $stmt = $db->prepare($sql);
    $stmt->execute($values);

    jsonOk(['insert_id' => $db->lastInsertId()]);
}

function actionDelete(string $table): void {
    requireWritable();
    $db = getDB();
    if (!isTableAllowed($db, $table)) jsonError('Table non autorisée.', 403);

    $body = json_decode(file_get_contents('php://input'), true);
    if (!isset($body['pk']) || !is_array($body['pk']) || empty($body['pk'])) {
        jsonError('Paramètre pk manquant.');
    }

    $pkMap = $body['pk'];

    $colStmt = $db->prepare("SHOW COLUMNS FROM " . quoteIdentifier($table));
    $colStmt->execute();
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $whereClauses = [];
    $params       = [];
    foreach ($pkMap as $pkCol => $pkVal) {
        if (!in_array($pkCol, $columns, true)) jsonError("Colonne PK inconnue : $pkCol");
        $whereClauses[] = quoteIdentifier($pkCol) . ' = ?';
        $params[]       = $pkVal;
    }

    $sql  = "DELETE FROM " . quoteIdentifier($table) . " WHERE " . implode(' AND ', $whereClauses);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    jsonOk(['affected' => $stmt->rowCount()]);
}

// ---------- Routeur ----------
$action = $_GET['action'] ?? '';
$table  = $_GET['table']  ?? '';

try {
    match($action) {
        'tables'  => actionTables(),
        'columns' => actionColumns($table),
        'rows'    => actionRows($table),
        'update'  => actionUpdate($table),
        'insert'  => actionInsert($table),
        'delete'  => actionDelete($table),
        default   => jsonError("Action inconnue : $action", 404),
    };
} catch (PDOException $e) {
    jsonError('Erreur base de données : ' . $e->getMessage(), 500);
} catch (Throwable $e) {
    jsonError('Erreur serveur : ' . $e->getMessage(), 500);
}
