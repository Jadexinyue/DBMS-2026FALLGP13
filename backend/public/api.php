<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../accounts.php';
require __DIR__ . '/../reservations.php';
require __DIR__ . '/../tableside.php';
require __DIR__ . '/../kitchen.php';
require __DIR__ . '/../validation.php';
require __DIR__ . '/../floor.php';
require __DIR__ . '/../sales.php';
require __DIR__ . '/../dining.php';
require __DIR__ . '/../workforce.php';
require __DIR__ . '/../operations.php';
require __DIR__ . '/../reports.php';
require __DIR__ . '/../tips.php';

header('Content-Type: application/json; charset=utf-8');
try {
    $action = $_GET['action'] ?? '';
    $read = ['session','reservations','host','menu','tableOrder','kitchen','waitlist','slots','server','bill','history','profile',
        'dashboard','orders','ops','attendance','members','pools','poolDetail','requests'];
    $write = ['register','guestLogin','staffLogin','logout','reserve','cancel','seat','bindTable','placeRound','advanceTicket',
        'joinWait','leaveWait','seatOther','arrivalStatus','tableAction','posRound','serviceItem','pay','review','joinRewards',
        'clock','request','decision','schedule','manage','expense','reply','allocate'];
    if (!in_array($action, array_merge($read, $write), true)) reject(404, 'Unknown endpoint.');
    $method = in_array($action, $read, true) ? 'GET' : 'POST';
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        header('Allow: ' . $method);
        reject(405, 'Unsupported request method.');
    }
    if ($method === 'POST') {
        if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            if (empty($_SESSION['identity'])) header('X-SmartDine-Reauthenticate: 1');
            reject(403, 'Refresh the page before submitting.');
        }
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') reject(415, 'Expected a JSON request.');
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if (strlen($raw) > 16384) reject(413, 'The request is too large.');
        $input = json_decode($raw, true);
        if (!is_array($input)) reject(400, 'Invalid request.');
    }
    $result = match ($action) {
        'session' => ['service' => 'SmartDine', 'user' => sessionUser(),
                      'csrf' => $_SESSION['csrf'], 'now' => date('Y-m-d H:i:s')],
        'register' => registerGuest($input), 'guestLogin' => login($input, false), 'staffLogin' => login($input, true),
        'reservations' => myReservations(), 'reserve' => reserve($input), 'cancel' => cancelReservation($input),
        'host' => hostStation(), 'seat' => seatReservation($input),
        'menu' => menu(), 'bindTable' => bindTable($input), 'tableOrder' => tableOrder(), 'placeRound' => placeRound($input),
        'kitchen' => kitchenQueue(), 'advanceTicket' => advanceTicket($input),
        'waitlist'=>publicQueue(),'slots'=>['slots'=>query(db('sd_guest'),'SELECT service_time,capacity FROM SmartDineWeb.booking_slot WHERE capacity>0 ORDER BY service_time')->fetchAll()],
        'joinWait'=>changeWait($input,true),'leaveWait'=>changeWait($input,false),'seatOther'=>seatOther($input),
        'arrivalStatus'=>arrivalStatus($input),'tableAction'=>tableAction($input),
        'server'=>serverDesk(),'posRound'=>placeRound($input,true),'serviceItem'=>serviceItem($input),'bill'=>billView(),'pay'=>takePayment($input),
        'history'=>diningHistory(),'review'=>reviewVisit($input),'joinRewards'=>joinRewards(),
        'profile'=>staffProfile(),'clock'=>timeClock($input),'request'=>newRequest($input),'requests'=>requestList(),
        'decision'=>decideRequest($input),'schedule'=>scheduleShift($input),'manage'=>manage($input),'attendance'=>employeeAttendance(),
        'dashboard'=>dashboard(),'orders'=>managerOrders(),'ops'=>operations(),'members'=>members(),
        'expense'=>addExpense($input),'reply'=>replyReview($input),'pools'=>pools(),'poolDetail'=>poolDetail(),'allocate'=>allocatePool($input),
        'logout' => (function () {
            $_SESSION = [];
            session_destroy();
            setcookie(session_name(), '', ['expires' => 1, 'path' => appBase(), 'httponly' => true, 'samesite' => 'Lax']);
            return ['signedOut' => true];
        })(),
    };
    if (isset($GLOBALS['sqlNs'])) header('Server-Timing: db;dur='.number_format($GLOBALS['sqlNs']/1e6,3,'.',''));
    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (RequestError $error) {
    http_response_code($error->getCode());
    echo json_encode(['error' => $error->getMessage()]);
} catch (Throwable $error) {
    // Log codes and file locations locally; SQL messages can include submitted values.
    error_log(sprintf('SmartDine %s (%s) at %s:%d', get_class($error), $error->getCode(), $error->getFile(), $error->getLine()));
    $conflict = $error instanceof PDOException && in_array((int)($error->errorInfo[1] ?? 0), [1062,1205,1213,1644], true);
    http_response_code($conflict ? 409 : 503);
    echo json_encode(['error' => $conflict ? 'The record changed. Refresh and try again.' :
        'The database request could not be completed. Please try again.']);
}
