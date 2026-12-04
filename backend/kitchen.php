<?php
declare(strict_types=1);

const TICKET_FROM = " FROM ORDER_ITEM i
    JOIN SUB_ORDER s ON s.sub_order_id=i.sub_order_id
    JOIN `ORDER` o ON o.order_id=s.order_id
    JOIN DINING_SESSION d ON d.session_id=o.session_id
    JOIN RESTAURANT_TABLE t ON t.table_id=d.active_table_guard
    JOIN MENU_ITEM m ON m.menu_item_id=i.menu_item_id
    JOIN PREP_STATION p ON p.station_id=m.station_id
    JOIN SmartDineWeb.kitchen_assignment a ON a.station_id=p.station_id
    WHERE a.employee_id=? AND d.session_status='Active' AND o.order_status IN ('Open','Paid') ";

function kitchenQueue(): array {
    $employee = identity('kitchen')['id'];
    $pdo = db('sd_kitchen');
    $stations = query($pdo, 'SELECT p.station_id,p.station_name,p.station_status FROM PREP_STATION p
        JOIN SmartDineWeb.kitchen_assignment a ON a.station_id=p.station_id WHERE a.employee_id=?
        ORDER BY p.station_id', [$employee])->fetchAll();
    $tickets = query($pdo, 'SELECT i.order_item_id,i.item_status,i.notes,m.menu_item_id,m.item_name,m.item_image IS NOT NULL AS has_image,p.station_id,p.station_name,
        s.sub_order_id,s.channel,s.submitted_at,o.order_id,t.table_number' . TICKET_FROM .
        "AND i.item_status <> 'CANCELLED' ORDER BY s.submitted_at,i.order_item_id", [$employee])->fetchAll();
    return ['stations' => $stations, 'tickets' => $tickets];
}

function advanceTicket(array $input): array {
    $employee = identity('kitchen')['id'];
    $id = positiveId($input['id'] ?? null);
    $target = field($input, 'target', 12);
    $previous = ['PREPARING' => 'QUEUED', 'READY' => 'PREPARING'];
    if (!isset($previous[$target])) reject(422, 'Choose a kitchen preparation step.');
    $pdo = db('sd_kitchen');
    return transaction($pdo, function () use ($pdo, $employee, $id, $target, $previous) {
        $ticket = query($pdo, 'SELECT i.item_status,s.sub_order_id' . TICKET_FROM .
            'AND i.order_item_id=? FOR UPDATE', [$employee,$id])->fetch();
        if (!$ticket) reject(404, 'This ticket is unavailable at your station.');
        if ($ticket['item_status'] === $target) return ['status' => $target];
        if ($ticket['item_status'] !== $previous[$target]) reject(409, 'The ticket has changed. Refresh the kitchen queue.');
        query($pdo, 'UPDATE ORDER_ITEM SET item_status=? WHERE order_item_id=?', [$target,$id]);
        // The round lock serializes cooks on different portions or stations of the same round.
        roundStatus($pdo,(int)$ticket['sub_order_id']);
        return ['status' => $target];
    });
}

function roundStatus(PDO $pdo,int $round): void {
        query($pdo, "UPDATE SUB_ORDER SET status=(
            SELECT CASE
                WHEN COUNT(*)=0 THEN 'Cancelled'
                WHEN SUM(item_status='SERVED')=COUNT(*) THEN 'Served'
                WHEN SUM(item_status IN ('READY','SERVED'))=COUNT(*) THEN 'Ready'
                WHEN SUM(item_status='QUEUED')=COUNT(*) THEN 'Queued'
                ELSE 'Preparing' END
            FROM ORDER_ITEM WHERE sub_order_id=? AND item_status<>'CANCELLED'
          ) WHERE sub_order_id=?", [$round,$round]);
}
