<?php
declare(strict_types=1);

const PERSONNEL_REQUESTS=['Time off','Promotion','Resignation'];
const DISH_REQUESTS=['Add item','Remove item','Stock alert','Availability'];
function entries(PDO $pdo,int $id): array {
    return query($pdo,'SELECT t.*,s.scheduled_start,s.scheduled_end,j.role_name,
        TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)-60*t.break_minutes AS work_seconds,
        ROUND((TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)-60*t.break_minutes)/3600,2) AS hours
        FROM TIME_ENTRY t LEFT JOIN SHIFT s ON s.shift_id=t.shift_id LEFT JOIN JOB_ROLE j ON j.role_id=s.role_id
        WHERE t.employee_id=? ORDER BY t.clock_in DESC,t.time_entry_id DESC',[$id])->fetchAll();
}
function employeeAttendance(): array {
    identity('manager');return ['entries'=>entries(db('sd_manager'),positiveId($_GET['employee']??null))];
}
function staffProfile(): array {
    $id=identity('staff')['id'];$pdo=db('sd_staff');
    $employee=query($pdo,'SELECT employee_id,employee_name,hire_date,supervisor_id FROM EMPLOYEE WHERE employee_id=?',[$id])->fetch();
    $roles=query($pdo,'SELECT j.role_name FROM EMPLOYEE_ROLE e JOIN JOB_ROLE j ON j.role_id=e.role_id WHERE e.employee_id=?',[$id])->fetchAll(PDO::FETCH_COLUMN);
    $shifts=query($pdo,'SELECT s.*,j.role_name FROM SHIFT s JOIN JOB_ROLE j ON j.role_id=s.role_id WHERE s.employee_id=? ORDER BY scheduled_start DESC',[$id])->fetchAll();
    $tips=query($pdo,'SELECT COALESCE(SUM(amount),0) FROM TIP_ALLOCATION WHERE employee_id=?',[$id])->fetchColumn();
    $requests=query($pdo,'SELECT * FROM SmartDineWeb.staff_request WHERE employee_id=? ORDER BY request_id DESC',[$id])->fetchAll();
    return compact('employee','roles','shifts','tips','requests')+['entries'=>entries($pdo,$id)];
}
function timeClock(array $in): array {
    $id=identity('staff')['id'];$pdo=db('sd_staff');$action=choice($in['direction']??null,['in','out']);
    return withLock($pdo,'SmartDine:clock:'.$id,fn()=>transaction($pdo,function() use($pdo,$id,$action,$in){
        $entry=query($pdo,'SELECT time_entry_id,shift_id,TIMESTAMPDIFF(MINUTE,clock_in,NOW()) AS elapsed FROM TIME_ENTRY
            WHERE employee_id=? AND clock_out IS NULL ORDER BY clock_in DESC LIMIT 1 FOR UPDATE',[$id])->fetch();
        if ($action==='in') {
            if ($entry) return ['entry'=>(int)$entry['time_entry_id']];
            // Prefer a shift already in progress, then the next scheduled start within 15 minutes.
            $shift=query($pdo,"SELECT shift_id FROM SHIFT WHERE employee_id=? AND scheduled_start<=DATE_ADD(NOW(),INTERVAL 15 MINUTE)
                AND scheduled_end>NOW() AND shift_status IN ('Scheduled','In progress')
                ORDER BY (scheduled_start<=NOW()) DESC,ABS(TIMESTAMPDIFF(SECOND,NOW(),scheduled_start)),shift_id LIMIT 1",[$id])->fetchColumn()?:null;
            query($pdo,'INSERT INTO TIME_ENTRY(shift_id,employee_id,clock_in) VALUES(?,?,NOW())',[$shift,$id]);
            $entryId=(int)$pdo->lastInsertId();
            if ($shift) query($pdo,"UPDATE SHIFT SET shift_status='In progress' WHERE shift_id=?",[$shift]);
            return ['entry'=>$entryId];
        }
        if (!$entry) reject(409,'You are already clocked out.');
        $break=filter_var($in['break']??0,FILTER_VALIDATE_INT);
        if ($break===false || $break<0 || $break>$entry['elapsed']) reject(422,'Break minutes must fit within this time entry.');
        query($pdo,'UPDATE TIME_ENTRY SET clock_out=NOW(),break_minutes=? WHERE time_entry_id=?',[$break,$entry['time_entry_id']]);
        if ($entry['shift_id']) query($pdo,"UPDATE SHIFT SET shift_status='Completed' WHERE shift_id=?",[$entry['shift_id']]);
        return ['entry'=>(int)$entry['time_entry_id']];
    }));
}
function requestList(): array {
    $id=identity('kitchen')['id']; $pdo=db('sd_kitchen');
    $requests=query($pdo,'SELECT * FROM SmartDineWeb.staff_request WHERE employee_id=? AND kind IN (\'Add item\',\'Remove item\',\'Stock alert\',\'Availability\') ORDER BY request_id DESC',[$id])->fetchAll();
    $dishes=query($pdo,'SELECT m.menu_item_id,m.item_name,m.current_price,m.availability,m.item_image IS NOT NULL AS has_image,p.station_name,
        (SELECT COUNT(*) FROM ORDER_ITEM i WHERE i.menu_item_id=m.menu_item_id AND i.item_status<>\'CANCELLED\') sold
        FROM MENU_ITEM m JOIN PREP_STATION p ON p.station_id=m.station_id JOIN SmartDineWeb.kitchen_assignment a ON a.station_id=p.station_id
        WHERE a.employee_id=? ORDER BY m.item_name',[$id])->fetchAll();
    return compact('requests','dishes');
}
function newRequest(array $in): array {
    $kind=choice($in['kind']??null,array_merge(DISH_REQUESTS,PERSONNEL_REQUESTS));
    $dish=in_array($kind,DISH_REQUESTS,true);
    $id=identity($dish?'kitchen':'staff')['id'];$pdo=db($dish?'sd_kitchen':'sd_staff');
    $subject=$dish?requiredText($in,'subject',160):$kind;
    $detail=requiredText($in,'detail',1000); $item=null;$target=null;
    if ($kind==='Availability') {
        $item=positiveId($in['item']??null);$target=choice($in['target']??null,['Available','Suspended']);
        if (!query($pdo,'SELECT 1 FROM MENU_ITEM m JOIN SmartDineWeb.kitchen_assignment a ON a.station_id=m.station_id
            WHERE a.employee_id=? AND m.menu_item_id=?',[$id,$item])->fetchColumn()) reject(403,'Choose an item assigned to your station.');
    }
    query($pdo,'INSERT INTO SmartDineWeb.staff_request(employee_id,kind,subject,detail,menu_item_id,target_availability) VALUES(?,?,?,?,?,?)',
        [$id,$kind,$subject,$detail,$item,$target]);
    return ['request'=>(int)$pdo->lastInsertId()];
}
function decideRequest(array $in): array {
    $actor=identity('manager')['id'];$pdo=db('sd_manager');$id=positiveId($in['id']??null);
    $status=choice($in['status']??null,['Approved','Declined']);
    return transaction($pdo,function() use($pdo,$id,$actor,$status){
        $r=query($pdo,'SELECT * FROM SmartDineWeb.staff_request WHERE request_id=? FOR UPDATE',[$id])->fetch();
        if (!$r) reject(404,'Request not found.');
        if ($r['status']===$status) return ['status'=>$status];
        if ($r['status']!=='Pending') reject(409,'This request has already been reviewed.');
        if ($r['kind']==='Availability' && $status==='Approved') query($pdo,'UPDATE MENU_ITEM SET availability=? WHERE menu_item_id=?',[$r['target_availability'],$r['menu_item_id']]);
        query($pdo,'UPDATE SmartDineWeb.staff_request SET status=?,reviewed_by=?,reviewed_at=NOW() WHERE request_id=?',[$status,$actor,$id]);
        return ['status'=>$status];
    });
}
function shiftDate(array $in,string $key): string {
    $value=str_replace('T',' ',requiredText($in,$key,19));
    if (strlen($value)===16) $value.=':00';
    $time=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$value);
    if (!$time || $time->format('Y-m-d H:i:s')!==$value) reject(422,'Enter a valid shift time.');
    return $value;
}
function scheduleShift(array $in): array {
    identity('manager');$pdo=db('sd_manager');$id=positiveId($in['employee']??null);$role=positiveId($in['role']??null);
    $start=shiftDate($in,'start');$end=shiftDate($in,'end');
    if ($end<=$start) reject(422,'The shift must end after its start.');
    return transaction($pdo,function() use($pdo,$id,$role,$start,$end){
        $status=query($pdo,'SELECT employment_status FROM EMPLOYEE WHERE employee_id=? FOR UPDATE',[$id])->fetchColumn();
        if ($status!=='Active' || !query($pdo,'SELECT 1 FROM EMPLOYEE_ROLE WHERE employee_id=? AND role_id=?',[$id,$role])->fetchColumn()) reject(422,'Choose an active employee qualified for this role.');
        if (query($pdo,"SELECT 1 FROM SHIFT WHERE employee_id=? AND shift_status<>'Cancelled' AND scheduled_start<? AND scheduled_end>? LIMIT 1",[$id,$end,$start])->fetchColumn()) reject(409,'The employee already has a shift during this period.');
        query($pdo,'INSERT INTO SHIFT(employee_id,role_id,scheduled_start,scheduled_end) VALUES(?,?,?,?)',[$id,$role,$start,$end]);
        return ['shift'=>(int)$pdo->lastInsertId()];
    });
}
