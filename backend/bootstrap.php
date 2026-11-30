<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Singapore');
function appBase(): string {
    return rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/index.php')),'/').'/';
}
$base=appBase();
session_name($base==='/'?'smartdine_live':'smartdine_live_'.substr(hash('sha256',$base),0,8));
session_set_cookie_params(['path' => $base, 'httponly' => true, 'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

final class RequestError extends RuntimeException {}

function reject(int $status, string $message): never {
    throw new RequestError($message, $status);
}

function db(string $service): PDO {
    static $connections = [];
    if (!isset($connections[$service])) {
        $path = getenv('SMARTDINE_CONFIG');
        if (!$path || !is_readable($path)) {
            throw new RuntimeException('Missing local database configuration.');
        }
        $config = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $pdo = new PDO($config['dsn'], $service, $config['accounts'][$service], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+08:00'");
        $connections[$service] = $pdo;
    }
    return $connections[$service];
}

function query(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $start = hrtime(true);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    } catch (PDOException $e) {
        $source=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0];
        error_log(sprintf('Database error %d in %s:%d',(int)($e->errorInfo[1]??0),basename($source['file']),$source['line']));
        throw $e;
    }
    $GLOBALS['sqlNs'] = ($GLOBALS['sqlNs'] ?? 0) + hrtime(true) - $start;
    return $stmt;
}

function transaction(PDO $pdo, callable $operation): mixed {
    $pdo->beginTransaction();
    try {
        $result = $operation();
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function withLock(PDO $pdo, string $key, callable $operation): mixed {
    if ((int)query($pdo, 'SELECT GET_LOCK(?, 5)', [$key])->fetchColumn() !== 1) {
        reject(409, 'Another request is in progress. Please try again.');
    }
    try {
        return $operation();
    } finally {
        query($pdo, 'SELECT RELEASE_LOCK(?)', [$key]);
    }
}

function signIn(array $identity): void {
    $carry = empty($_SESSION['identity']) && $identity['role'] === 'guest'
        ? array_intersect_key($_SESSION, array_flip(['tableVisits','seenVisits','waitOwner'])) : [];
    session_regenerate_id(true);
    $_SESSION = $carry + ['identity' => $identity, 'csrf' => bin2hex(random_bytes(32))];
}

function field(array $input, string $key, int $max = 120): string {
    $value = $input[$key] ?? '';
    if (!is_string($value) || mb_strlen($value) > $max) reject(422, 'Please check the form fields.');
    return trim($value);
}

function phoneNumber(string $value): string {
    $digits = preg_replace('/\D/', '', $value);
    if (!preg_match('/^[+0-9 ().-]+$/D', $value) || !preg_match('/^\d{7,15}$/D', $digits)) {
        reject(422, 'Enter a valid phone number including your country code, if applicable.');
    }
    return $digits;
}

function positiveId(mixed $value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
    if ($id === false) reject(422, 'Enter a valid number.');
    return $id;
}
