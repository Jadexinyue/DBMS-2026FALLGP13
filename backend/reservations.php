<?php
declare(strict_types=1);

const BOOKING_COLUMNS = 'r.reservation_id, r.contact_name, r.reserved_for, r.party_size, r.status,
    w.contact_phone, s.session_id, t.table_number';
const BOOKING_JOINS = ' FROM RESERVATION r
    LEFT JOIN SmartDineWeb.reservation_contact w ON w.reservation_id=r.reservation_id
    LEFT JOIN DINING_SESSION s ON s.reservation_id=r.reservation_id
    LEFT JOIN RESTAURANT_TABLE t ON t.table_id=s.table_id ';

function myReservations(): array {
    $user = identity('guest');
    return ['reservations' => query(db('sd_guest'), 'SELECT ' . BOOKING_COLUMNS . BOOKING_JOINS .
        'WHERE r.customer_id=? ORDER BY r.reservation_id DESC', [$user['id']])->fetchAll()];
}

function reserve(array $input): array {
    $customer = identity('guest')['id'];
    $name = field($input, 'name');
    $phone = field($input, 'phone', 32);
    phoneNumber($phone);
    $party = positiveId($input['party'] ?? null);
    $slot = field($input, 'slot', 19);
    $request = field($input, 'requestId', 36);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $slot);
    if ($name === '' || $party > 8) reject(422, 'Enter a guest name and a party size between 1 and 8.');
    if (!$date || $date->format('Y-m-d H:i:s') !== $slot) {
        reject(422, 'Choose a valid reservation date and service time.');
    }
    if (!preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $request)) reject(422, 'Refresh the reservation form and try again.');
    $pdo = db('sd_guest');
    return withLock($pdo, 'SmartDine:slot:' . $slot, function () use ($pdo, $customer, $name, $phone, $party, $slot, $request, $date) {
        return transaction($pdo, function () use ($pdo, $customer, $name, $phone, $party, $slot, $request, $date) {
            $prior = query($pdo, 'SELECT r.*, w.contact_phone FROM SmartDineWeb.reservation_contact w
                JOIN RESERVATION r ON r.reservation_id=w.reservation_id WHERE w.request_id=?', [$request])->fetch();
            if ($prior) {
                if ((int)$prior['customer_id'] !== $customer || $prior['contact_name'] !== $name || $prior['reserved_for'] !== $slot ||
                    (int)$prior['party_size'] !== $party || $prior['contact_phone'] !== $phone) {
                    reject(409, 'This submission already exists. Refresh your reservations.');
                }
                return ['id' => (int)$prior['reservation_id']];
            }
            if ($date <= new DateTimeImmutable()) reject(422, 'Choose a time slot that has not started yet.');
            $booked = query($pdo, "SELECT COALESCE(SUM(party_size),0) FROM RESERVATION
                WHERE status='Confirmed' AND reserved_for=?", [$slot])->fetchColumn();
            $capacity=query($pdo,'SELECT capacity FROM SmartDineWeb.booking_slot WHERE service_time=? FOR UPDATE',[$date->format('H:i:s')])->fetchColumn();
            if ($capacity===false || (int)$booked + $party > (int)$capacity) reject(409, 'There is not enough room for this party in the selected time slot.');
            query($pdo, "INSERT INTO RESERVATION (customer_id,contact_name,reserved_for,party_size,status)
                VALUES (?,?,?,?,'Confirmed')", [$customer,$name,$slot,$party]);
            $id = (int)$pdo->lastInsertId();
            query($pdo, 'INSERT INTO SmartDineWeb.reservation_contact (reservation_id,contact_phone,request_id)
                VALUES (?,?,?)', [$id, $phone, $request]);
            return ['id' => $id];
        });
    });
}

function cancelReservation(array $input): array {
    $customer = identity('guest')['id'];
    $id = positiveId($input['id'] ?? null);
    $pdo = db('sd_guest');
    $changed = query($pdo, "UPDATE RESERVATION SET status='Cancelled'
        WHERE reservation_id=? AND customer_id=? AND status='Confirmed'", [$id,$customer])->rowCount();
    if (!$changed && !query($pdo, "SELECT 1 FROM RESERVATION WHERE reservation_id=? AND customer_id=? AND status='Cancelled'", [$id,$customer])->fetchColumn()) {
        reject(409, 'This reservation is unavailable for cancellation. Refresh your list.');
    }
    return ['id' => $id];
}

function hostStation(): array {
    identity('host');
    $pdo = db('sd_host');
    $id = $_GET['id'] ?? '';
    $page = positiveId($_GET['page'] ?? 1);
    $offset = ($page - 1) * 30;
    $rows = $id !== ''
        ? query($pdo, 'SELECT ' . BOOKING_COLUMNS . BOOKING_JOINS . 'WHERE r.reservation_id=?', [positiveId($id)])->fetchAll()
        : query($pdo, 'SELECT ' . BOOKING_COLUMNS . BOOKING_JOINS .
            "WHERE r.status='Confirmed' AND r.reserved_for >= CURRENT_DATE
             ORDER BY r.reserved_for,r.reservation_id LIMIT 31 OFFSET " . $offset)->fetchAll();
    $tables = query($pdo, "SELECT t.table_id,t.table_number,t.capacity,t.table_status,t.maintenance_status,
        s.session_id,s.reservation_id,s.guest_count,o.order_id,o.order_status,
        CASE WHEN t.table_status IN ('Dirty','Cleaning') THEN (SELECT d.session_id FROM DINING_SESSION d
            WHERE d.table_id=t.table_id AND d.session_status='Completed' ORDER BY d.left_at DESC,d.session_id DESC LIMIT 1) END last_session_id
        FROM RESTAURANT_TABLE t
        LEFT JOIN DINING_SESSION s ON s.active_table_guard=t.table_id LEFT JOIN `ORDER` o ON o.session_id=s.session_id ORDER BY t.table_number")->fetchAll();
    $count = query($pdo, "SELECT COUNT(*) FROM RESERVATION WHERE status='Confirmed' AND reserved_for >= CURRENT_DATE")->fetchColumn();
    $wait=query($pdo,"SELECT waitlist_id,contact_name,party_size,joined_at,status FROM WAITLIST_ENTRY
        WHERE status IN ('Waiting','Called') ORDER BY joined_at,waitlist_id")->fetchAll();
    $payments=query($pdo,"SELECT p.payment_id,p.order_id,p.method,p.amount,p.tip_amount,p.paid_at,t.table_number FROM PAYMENT p
        JOIN `ORDER` o ON o.order_id=p.order_id JOIN DINING_SESSION d ON d.session_id=o.session_id
        JOIN RESTAURANT_TABLE t ON t.table_id=d.table_id WHERE p.payment_status='SUCCESS' ORDER BY p.payment_id DESC LIMIT 50")->fetchAll();
    return ['wait'=>$wait,'payments'=>$payments,'reservations' => array_slice($rows, 0, 30), 'more' => count($rows) > 30,
            'tables' => $tables, 'upcoming' => (int)$count];
}

function seatReservation(array $input): array {
    identity('host');
    $id = positiveId($input['id'] ?? null);
    $tableId = positiveId($input['table'] ?? null);
    $pdo = db('sd_host');
    return transaction($pdo, function () use ($pdo, $id, $tableId) {
        $table = query($pdo, 'SELECT * FROM RESTAURANT_TABLE WHERE table_id=? FOR UPDATE', [$tableId])->fetch();
        $booking = query($pdo, 'SELECT customer_id,party_size,status FROM RESERVATION WHERE reservation_id=? FOR UPDATE', [$id])->fetch();
        if (!$table || !$booking) reject(404, 'This table or reservation could not be found.');
        $prior = query($pdo, 'SELECT session_id,table_id FROM DINING_SESSION WHERE reservation_id=?', [$id])->fetch();
        if ($prior && (int)$prior['table_id'] === $tableId && $booking['status'] === 'Completed') {
            return ['session' => (int)$prior['session_id'], 'table' => $table['table_number']];
        }
        if ($prior || $booking['status'] !== 'Confirmed') reject(409, 'This reservation has already been handled.');
        if ($table['maintenance_status'] !== 'Good' || !in_array($table['table_status'], ['Available','Reserved'], true) ||
            $table['capacity'] < $booking['party_size'] ||
            query($pdo, 'SELECT 1 FROM DINING_SESSION WHERE active_table_guard=?', [$tableId])->fetchColumn()) {
            reject(409, 'This table is unavailable or too small. Choose another table.');
        }
        query($pdo, "INSERT INTO DINING_SESSION (customer_id,table_id,reservation_id,guest_count,session_status)
            VALUES (?,?,?,?,'Active')", [$booking['customer_id'],$tableId,$id,$booking['party_size']]);
        $session = (int)$pdo->lastInsertId();
        query($pdo, "UPDATE RESERVATION SET status='Completed' WHERE reservation_id=?", [$id]);
        query($pdo, "UPDATE RESTAURANT_TABLE SET table_status='Seated' WHERE table_id=?", [$tableId]);
        return ['session' => $session, 'table' => $table['table_number']];
    });
}
