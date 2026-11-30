<?php
declare(strict_types=1);

function reportingDates(PDO $pdo): array {
    // Anchor the default 30 calendar days to the most recent recorded restaurant activity.
    $anchor=date('Y-m-d');
    if (empty($_GET['from']) && empty($_GET['to'])) {
        $latest=query($pdo,"SELECT GREATEST(
            COALESCE((SELECT DATE(MAX(paid_at)) FROM PAYMENT WHERE payment_status='SUCCESS' AND paid_at<=NOW()),'1000-01-01'),
            COALESCE((SELECT DATE(MAX(seated_at)) FROM DINING_SESSION WHERE seated_at<=NOW()),'1000-01-01'),
            COALESCE((SELECT DATE(MAX(created_at)) FROM REVIEW WHERE created_at<=NOW()),'1000-01-01'),
            COALESCE((SELECT MAX(expense_date) FROM SmartDineWeb.expense WHERE expense_date<=CURRENT_DATE),'1000-01-01'))")->fetchColumn();
        if ($latest && $latest!=='1000-01-01') $anchor=$latest;
    }
    $end=dayValue($_GET['to']??$anchor);
    $start=dayValue($_GET['from']??(new DateTimeImmutable($end))->modify('-29 days')->format('Y-m-d'));
    $from=$_GET['startTime']??'00:00';$to=$_GET['endTime']??'23:59';
    foreach([$from,$to] as $time) if (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)) reject(422,'Choose a valid reporting time.');
    $first=$start.' '.$from.':00';
    $last=(new DateTimeImmutable($end.' '.$to))->modify('+1 minute')->format('Y-m-d H:i:s');
    if ($last<=$first) reject(422,'The report must end after its start.');
    return [$first,$last];
}
function dashboard(): array {
    identity('manager');$pdo=db('sd_manager');$period=reportingDates($pdo);
    $queries=[
        'sales'=>"SELECT COUNT(*) paid,COALESCE(SUM(amount),0) revenue,COALESCE(SUM(tip_amount),0) tips,COALESCE(AVG(amount),0) average_check
            FROM PAYMENT WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<?",
        'visits'=>'SELECT COUNT(*) visits,COUNT(o.order_id) orders,(SELECT COUNT(*) FROM RESTAURANT_TABLE) tables_count FROM DINING_SESSION d
            LEFT JOIN `ORDER` o ON o.session_id=d.session_id WHERE d.seated_at>=? AND d.seated_at<?',
        'ratings'=>'SELECT COUNT(*) reviews,AVG(rating) average_rating,COALESCE(SUM(rating>=4),0) positive FROM REVIEW WHERE created_at>=? AND created_at<?',
        'daily'=>"SELECT DATE(paid_at) day,SUM(amount) amount FROM PAYMENT WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<? GROUP BY DATE(paid_at) ORDER BY day",
        'methods'=>"SELECT method,SUM(amount) amount FROM PAYMENT WHERE payment_status='SUCCESS' AND paid_at>=? AND paid_at<? GROUP BY method ORDER BY amount DESC",
        'popular'=>"SELECT m.item_name,COUNT(*) portions FROM SUB_ORDER s JOIN ORDER_ITEM i ON i.sub_order_id=s.sub_order_id JOIN MENU_ITEM m ON m.menu_item_id=i.menu_item_id
            WHERE s.submitted_at>=? AND s.submitted_at<? AND i.item_status<>'CANCELLED' GROUP BY m.menu_item_id,m.item_name ORDER BY portions DESC,m.menu_item_id LIMIT 5",
        'reviews'=>'SELECT r.review_id,r.session_id,r.rating,r.comment,r.created_at,a.reply FROM REVIEW r LEFT JOIN SmartDineWeb.review_reply a ON a.review_id=r.review_id
            WHERE r.created_at>=? AND r.created_at<? ORDER BY r.created_at DESC,r.review_id DESC LIMIT 100',
        'expenses'=>'SELECT expense_id,description,expense_date,amount FROM SmartDineWeb.expense WHERE expense_date>=? AND expense_date<? ORDER BY expense_date DESC,expense_id DESC',
    ];
    $result=[];
    foreach ($queries as $key=>$sql) {
        $bounds=$key==='expenses'?[substr($period[0],0,10),(new DateTimeImmutable($period[1]))->modify('-1 second')->modify('+1 day')->format('Y-m-d')]:$period;
        $stmt=query($pdo,$sql,$bounds);$result[$key]=in_array($key,['sales','visits','ratings'],true)?$stmt->fetch():$stmt->fetchAll();
    }
    return $result+['from'=>$period[0],'to'=>(new DateTimeImmutable($period[1]))->modify('-1 second')->format('Y-m-d H:i:s')];
}
function managerOrders(): array {
    identity('manager');$page=pageNumber();$pdo=db('sd_manager');
    $q=field($_GET,'q',20);$conditions=[];$args=[];
    if ($q!=='') {$conditions[]='o.order_id=?';$args[]=lookupNumber($q);}
    if (!empty($_GET['from']) || !empty($_GET['to'])) {
        $conditions[]='d.seated_at>=? AND d.seated_at<?';$args=array_merge($args,reportingDates($pdo));
    }
    $sql='SELECT o.order_id,o.order_status,o.total_amount,t.table_number,d.seated_at,
        (SELECT COUNT(*) FROM SUB_ORDER s WHERE s.order_id=o.order_id) rounds
        FROM `ORDER` o JOIN DINING_SESSION d ON d.session_id=o.session_id JOIN RESTAURANT_TABLE t ON t.table_id=d.table_id';
    if ($conditions) $sql.=' WHERE '.implode(' AND ',$conditions);
    $data=query($pdo,$sql." ORDER BY (o.order_status='Open') DESC,o.order_id DESC LIMIT 21 OFFSET ".(($page-1)*20),$args)->fetchAll();
    return ['orders'=>array_slice($data,0,20),'more'=>count($data)>20];
}
function addExpense(array $in): array {
    $actor=identity('manager')['id'];$pdo=db('sd_manager');$key=requestKey($in);$date=dayValue(requiredText($in,'date',10));
    $amount=cents($in['amount']??null);$desc=requiredText($in,'description',200);
    if (!$amount) reject(422,'Expense amount must be positive.');
    return withLock($pdo,'SmartDine:expense:'.$key,function() use($pdo,$key,$date,$desc,$amount,$actor){
        $row=query($pdo,'SELECT * FROM SmartDineWeb.expense WHERE request_id=?',[$key])->fetch();
        if ($row) {
            if ($row['expense_date']!==$date || $row['description']!==$desc || cents($row['amount'])!==$amount || (int)$row['employee_id']!==$actor) reject(409,'This expense reference is already in use.');
            return ['expense'=>(int)$row['expense_id']];
        }
        query($pdo,'INSERT INTO SmartDineWeb.expense(request_id,expense_date,description,amount,employee_id) VALUES(?,?,?,?,?)',[$key,$date,$desc,cash($amount),$actor]);
        return ['expense'=>(int)$pdo->lastInsertId()];
    });
}
function replyReview(array $in): array {
    $actor=identity('manager')['id'];$pdo=db('sd_manager');$id=positiveId($in['id']??null);$reply=requiredText($in,'reply',2000);
    if (!query($pdo,'SELECT 1 FROM REVIEW WHERE review_id=?',[$id])->fetchColumn()) reject(404,'Review not found.');
    query($pdo,'INSERT INTO SmartDineWeb.review_reply(review_id,employee_id,reply,replied_at) VALUES(?,?,?,NOW())
        ON DUPLICATE KEY UPDATE employee_id=VALUES(employee_id),reply=VALUES(reply),replied_at=NOW()',[$id,$actor,$reply]);
    return ['review'=>$id];
}
