<?php
declare(strict_types=1);

function menu(): array {
    $pdo = db('sd_guest');
    return [
        'categories' => query($pdo, 'SELECT category_id,category_name FROM MENU_CATEGORY ORDER BY category_id')->fetchAll(),
        'items' => query($pdo, 'SELECT menu_item_id,category_id,station_id,item_name,current_price,availability,
            item_image IS NOT NULL AS has_image,SHA2(item_image,256) AS image_version FROM MENU_ITEM ORDER BY menu_item_id')->fetchAll(),
    ];
}

function activeVisit(PDO $pdo, int $table, ?int $expected, bool $lock = false): array {
    $sql = "SELECT t.table_id,t.table_number,t.table_status,d.session_id,d.guest_count,d.customer_id,
        o.order_id,o.order_status,o.tax_amount,o.total_amount FROM RESTAURANT_TABLE t
        JOIN DINING_SESSION d ON d.active_table_guard=t.table_id
        LEFT JOIN `ORDER` o ON o.session_id=d.session_id WHERE t.table_id=?";
    $row = query($pdo, $sql . ($lock ? ' FOR UPDATE' : ''), [$table])->fetch();
    if (!$row || ($expected !== null && (int)$row['session_id'] !== $expected)) {
        reject(409, 'This table has no matching active visit. Check the number with your host.');
    }
    return $row;
}

function orderingNotice(array $row): ?string {
    if (($row['order_id'] !== null && $row['order_status'] !== 'Open') ||
        !in_array($row['table_status'], ['Seated','Occupied','Ordered'], true)) {
        return 'Ordering is closed for this table. Please check with your host.';
    }
    // The unified QR trigger checks the customer on the seated visit. No browser login is required.
    if ($row['customer_id'] !== null && query(db('sd_auth'), "SELECT 1 FROM CUSTOMER c
        JOIN USER_ACCOUNT a ON a.account_id=c.account_id WHERE c.customer_id=? AND a.account_status<>'ACTIVE'",
        [$row['customer_id']])->fetchColumn()) {
        return 'This visit requires staff ordering. Please ask your server.';
    }
    return null;
}

function bindTable(array $input): array {
    $pdo = db('sd_guest');
    if (array_key_exists('table', $input)) {
        // The original QR URL identifies the table by its primary key.
        $table = positiveId($input['table']);
    } else {
        $code = strtoupper(field($input, 'code', 100));
        if (preg_match('/^T?([0-9]{1,9})$/D', $code, $m)) {
            $code = 'T' . str_pad((string)(int)$m[1], 2, '0', STR_PAD_LEFT);
        }
        $table = query($pdo, 'SELECT table_id FROM RESTAURANT_TABLE WHERE table_number=? OR qr_code=?',
            [$code,$code])->fetchColumn();
        if (!$table) reject(404, 'Table not found. Check the number or QR code on your table.');
    }
    $expected = array_key_exists('session', $input) ? positiveId($input['session']) : null;
    $row = activeVisit($pdo, (int)$table, $expected);
    if (($row['order_id'] !== null && $row['order_status'] !== 'Open') || $row['table_status'] === 'Paid') {
        reject(409, 'Ordering is closed for this table. Please check with your host.');
    }
    $visit = (int)$row['session_id'];
    $_SESSION['tableVisits'][(int)$table] = $visit;
    $_SESSION['seenVisits'][$visit] = true;
    return ['table' => (int)$table, 'visit' => $visit];
}

function boundTable(int $visit): int {
    $table = array_search($visit, $_SESSION['tableVisits'] ?? [], true);
    if ($table === false) reject(403, 'Enter your table number or scan its QR code first.');
    return (int)$table;
}

function tableOrder(): array {
    $visit = positiveId($_GET['visit'] ?? null);
    $pdo = db('sd_guest');
    return transaction($pdo, function () use ($pdo, $visit) {
        $row = activeVisit($pdo, boundTable($visit), $visit);
        $notice = orderingNotice($row);
        unset($row['customer_id']);
        $items = $row['order_id'] === null ? [] : query($pdo, 'SELECT s.sub_order_id,s.channel,s.status AS round_status,
            i.order_item_id,i.item_status,i.unit_price,i.notes,m.item_name
            FROM SUB_ORDER s JOIN ORDER_ITEM i ON i.sub_order_id=s.sub_order_id
            JOIN MENU_ITEM m ON m.menu_item_id=i.menu_item_id
            WHERE s.order_id=? ORDER BY s.sub_order_id,i.order_item_id', [$row['order_id']])->fetchAll();
        return ['table' => $row, 'items' => $items, 'orderingNotice' => $notice];
    });
}

function cartQuantities(mixed $items): array {
    if (!is_array($items) || !array_is_list($items) || !$items) reject(422, 'Add a dish to your cart first.');
    $cart = [];
    foreach ($items as $item) {
        if (!is_array($item)) reject(422, 'Check the items in your cart.');
        $id = positiveId($item['id'] ?? null);
        $qty = positiveId($item['qty'] ?? null);
        if ($qty > 99 || isset($cart[$id])) reject(422, 'Choose between 1 and 99 of each dish.');
        $cart[$id] = $qty;
    }
    ksort($cart, SORT_NUMERIC);
    return $cart;
}

function placeRound(array $input, bool $staff=false): array {
    $visit = positiveId($input['visit'] ?? null);
    $employee = $staff ? identity('server')['id'] : null;
    $table = $staff ? positiveId($input['table']??null) : boundTable($visit);
    $cart = cartQuantities($input['items'] ?? null);
    $note = field($input, 'note', 500);
    $key = field($input, 'requestId', 36);
    if (!preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $key)) reject(422, 'Refresh your cart and try again.');
    $hash = hash('sha256', json_encode([$visit,$cart,$note], JSON_THROW_ON_ERROR));
    if ($staff) $hash = hash('sha256',"POS:$employee:$hash");
    $pdo = db($staff ? 'sd_service' : 'sd_guest');
    return transaction($pdo, function () use ($pdo, $table, $visit, $cart, $note, $key, $hash, $employee) {
        $row = activeVisit($pdo, $table, $visit, true);
        $prior = query($pdo, 'SELECT w.payload_hash,s.order_id,s.sub_order_id FROM SmartDineWeb.qr_submission w
            JOIN SUB_ORDER s ON s.sub_order_id=w.sub_order_id WHERE w.request_id=?', [$key])->fetch();
        if ($prior) {
            if (!hash_equals($prior['payload_hash'], $hash)) reject(409, 'This submission has already been used.');
            return ['order' => (int)$prior['order_id'], 'round' => (int)$prior['sub_order_id']];
        }
        if ($row['order_id'] && $row['order_status']!=='Open') reject(409,'This bill is closed.');
        if (!$employee && ($notice = orderingNotice($row))) reject(409, $notice);
        $params = implode(',', array_fill(0, count($cart), '?'));
        $dishes = query($pdo, "SELECT menu_item_id,current_price FROM MENU_ITEM
            WHERE availability='Available' AND menu_item_id IN ($params) ORDER BY menu_item_id FOR UPDATE",
            array_keys($cart))->fetchAll();
        if (count($dishes) !== count($cart)) reject(409, 'An item is unavailable. Refresh the menu and update your cart.');
        $order = (int)$row['order_id'];
        if (!$order) {
            query($pdo, 'INSERT INTO `ORDER` (session_id) VALUES (?)', [$visit]);
            $order = (int)$pdo->lastInsertId();
        }
        if ($employee) query($pdo, "INSERT INTO SUB_ORDER (order_id,employee_id,channel,status) VALUES (?,?,'Staff_POS','Queued')", [$order,$employee]);
        else query($pdo, "INSERT INTO SUB_ORDER (order_id,channel,status) VALUES (?,'QR_Code','Queued')", [$order]);
        $round = (int)$pdo->lastInsertId();
        $insert = $pdo->prepare("INSERT INTO ORDER_ITEM (sub_order_id,menu_item_id,unit_price,item_status,notes)
            VALUES (?,?,?,'QUEUED',?)");
        foreach ($dishes as $dish) {
            $id = (int)$dish['menu_item_id'];
            for ($portion = 0; $portion < $cart[$id]; $portion++) {
                $started=hrtime(true);
                $insert->execute([$round,$id,$dish['current_price'],$note === '' ? null : $note]);
                $GLOBALS['sqlNs'] += hrtime(true)-$started;
            }
        }
        // Use DECIMAL arithmetic and the same taxable base as the unified payment trigger.
        recalculateOrder($pdo,$order);
        query($pdo, 'INSERT INTO SmartDineWeb.qr_submission (sub_order_id,request_id,payload_hash) VALUES (?,?,?)',
            [$round,$key,$hash]);
        return ['order' => $order, 'round' => $round];
    });
}

function recalculateOrder(PDO $pdo,int $order): void {
    $subtotal=query($pdo,"SELECT COALESCE(SUM(i.unit_price),0) FROM SUB_ORDER s JOIN ORDER_ITEM i ON s.sub_order_id=i.sub_order_id
        WHERE s.order_id=? AND i.item_status<>'CANCELLED'",[$order])->fetchColumn();
    $discount=query($pdo,'SELECT discount_amount FROM `ORDER` WHERE order_id=? FOR UPDATE',[$order])->fetchColumn();
    $base=cents($subtotal)-cents($discount);$tax=intdiv($base*8+50,100);
    query($pdo,'UPDATE `ORDER` SET tax_amount=?,total_amount=? WHERE order_id=?',[cash($tax),cash($base+$tax),$order]);
}
