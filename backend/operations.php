<?php
declare(strict_types=1);

function operations(): array {
    identity('manager');$pdo=db('sd_manager');
    $queries=[
        'menu'=>'SELECT m.menu_item_id,m.item_name,m.category_id,m.station_id,m.current_price,m.availability,m.item_image IS NOT NULL AS has_image,c.category_name,p.station_name
            FROM MENU_ITEM m JOIN MENU_CATEGORY c ON c.category_id=m.category_id JOIN PREP_STATION p ON p.station_id=m.station_id ORDER BY m.menu_item_id',
        'categories'=>'SELECT * FROM MENU_CATEGORY ORDER BY category_name','stations'=>'SELECT * FROM PREP_STATION ORDER BY station_name',
        'roles'=>'SELECT role_id,role_name FROM JOB_ROLE ORDER BY role_name',
        'qualifications'=>'SELECT employee_id,role_id FROM EMPLOYEE_ROLE','assignments'=>'SELECT employee_id,station_id FROM SmartDineWeb.kitchen_assignment',
        'staff'=>'SELECT e.employee_id,e.employee_name,e.supervisor_id,e.employment_status,a.account_status,
            COALESCE((SELECT ROUND(SUM(TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)-t.break_minutes*60)/3600,2) FROM TIME_ENTRY t WHERE t.employee_id=e.employee_id),0) hours
            FROM EMPLOYEE e JOIN USER_ACCOUNT a ON a.account_id=e.account_id ORDER BY e.employee_id',
        'tables'=>'SELECT t.*,(SELECT COUNT(*) FROM DINING_SESSION d WHERE d.table_id=t.table_id) visits FROM RESTAURANT_TABLE t ORDER BY t.table_number',
        'requests'=>'SELECT r.*,e.employee_name FROM SmartDineWeb.staff_request r JOIN EMPLOYEE e ON e.employee_id=r.employee_id ORDER BY r.request_id DESC',
        'shifts'=>"SELECT shift_id,employee_id,scheduled_start,scheduled_end,shift_status FROM SHIFT WHERE scheduled_end>=CURRENT_DATE ORDER BY scheduled_start",
        'slots'=>'SELECT service_time,capacity FROM SmartDineWeb.booking_slot ORDER BY service_time'];
    $result=[];
    foreach ($queries as $key=>$sql) $result[$key]=query($pdo,$sql)->fetchAll();
    return $result;
}
function members(): array {
    identity('manager');$pdo=db('sd_manager');$page=pageNumber();$q=field($_GET,'q',100);
    $from=' FROM MEMBERSHIP m JOIN CUSTOMER c ON c.customer_id=m.customer_id JOIN USER_ACCOUNT a ON a.account_id=c.account_id';
    $where='';$args=[];
    if ($q!=='') {$where=' WHERE m.membership_id=? OR c.name LIKE ? OR a.phone=?';$args=[ctype_digit($q)?$q:0,'%'.$q.'%',$q];}
    $data=query($pdo,'SELECT m.membership_id,m.points_balance,m.member_status,m.joined_at,c.name,a.phone'.$from.$where.
        ' ORDER BY m.points_balance DESC,m.membership_id LIMIT 26 OFFSET '.(($page-1)*25),$args)->fetchAll();
    $summary=query($pdo,'SELECT member_status,COUNT(*) n FROM MEMBERSHIP GROUP BY member_status')->fetchAll();
    return ['members'=>array_slice($data,0,25),'more'=>count($data)>25,'summary'=>$summary];
}
function manage(array $in): array {
    $actor=identity('manager')['id'];$pdo=db('sd_manager');$type=choice($in['type']??null,['menu','category','station','employee','assignment','table','slot','member']);
    return transaction($pdo,function() use($pdo,$in,$type,$actor){
        $id=empty($in['id'])?null:positiveId($in['id']);
        switch($type) {
        case 'menu':
            $name=requiredText($in,'name',160);$cat=positiveId($in['category']??null);$station=positiveId($in['station']??null);
            $price=cash(cents($in['price']??null));$status=choice($in['status']??null,['Available','Suspended','Unavailable']);
            if (!query($pdo,'SELECT 1 FROM MENU_CATEGORY WHERE category_id=?',[$cat])->fetchColumn() || !query($pdo,'SELECT 1 FROM PREP_STATION WHERE station_id=?',[$station])->fetchColumn()) reject(422,'Choose a category and station.');
            if ($id) {
                $old=query($pdo,'SELECT station_id FROM MENU_ITEM WHERE menu_item_id=? FOR UPDATE',[$id])->fetchColumn();
                if (!$old) reject(404,'Dish not found.');
                if ($station!==(int)$old && query($pdo,"SELECT 1 FROM ORDER_ITEM i JOIN SUB_ORDER s ON s.sub_order_id=i.sub_order_id
                    JOIN `ORDER` o ON o.order_id=s.order_id JOIN DINING_SESSION d ON d.session_id=o.session_id
                    WHERE d.session_status='Active' AND i.menu_item_id=? AND i.item_status IN ('QUEUED','PREPARING') LIMIT 1",[$id])->fetchColumn()) reject(409,'Finish this dish’s active kitchen tickets before changing its station.');
                query($pdo,'UPDATE MENU_ITEM SET item_name=?,category_id=?,station_id=?,current_price=?,availability=? WHERE menu_item_id=?',[$name,$cat,$station,$price,$status,$id]);
            } else {query($pdo,'INSERT INTO MENU_ITEM(item_name,category_id,station_id,current_price,availability) VALUES(?,?,?,?,?)',[$name,$cat,$station,$price,$status]);$id=(int)$pdo->lastInsertId();}
            break;
        case 'category':
            $name=requiredText($in,'name',100);
            if ($id) query($pdo,'UPDATE MENU_CATEGORY SET category_name=? WHERE category_id=?',[$name,$id]);
            else {query($pdo,'INSERT INTO MENU_CATEGORY(category_name) VALUES(?)',[$name]);$id=(int)$pdo->lastInsertId();}
            break;
        case 'station':
            $status=choice($in['status']??null,['Active','Inactive']);
            if ($id) query($pdo,'UPDATE PREP_STATION SET station_status=? WHERE station_id=?',[$status,$id]);
            else {query($pdo,'INSERT INTO PREP_STATION(station_name,station_status) VALUES(?,?)',[requiredText($in,'name',100),$status]);$id=(int)$pdo->lastInsertId();}
            break;
        case 'employee':
            $id=positiveId($id);$emp=query($pdo,'SELECT account_id FROM EMPLOYEE WHERE employee_id=? FOR UPDATE',[$id])->fetchColumn();
            if (!$emp) reject(404,'Employee not found.');
            $r=query($pdo,'SELECT er.role_id,j.role_name FROM EMPLOYEE_ROLE er JOIN JOB_ROLE j ON j.role_id=er.role_id WHERE er.employee_id=?',[$id])->fetchAll();
            $isGM=query($pdo,"SELECT 1 FROM EMPLOYEE_ROLE er JOIN JOB_ROLE j ON er.role_id=j.role_id WHERE er.employee_id=? AND j.role_name='General Manager'",[$actor])->fetchColumn();
            if ($id===$actor || $id===101 || (!$isGM && in_array('General Manager',array_column($r,'role_name'),true))) reject(403,'This employee account is protected.');
            $name=requiredText($in,'name');$status=choice($in['status']??null,['Active','Inactive','Terminated']);
            $supervisor=empty($in['supervisor'])?null:positiveId($in['supervisor']);$parent=$supervisor;$chain=[$id=>true];
            while ($parent) {
                if (isset($chain[$parent])) reject(422,'A supervisor assignment cannot form a cycle.');
                $chain[$parent]=true;$row=query($pdo,'SELECT supervisor_id FROM EMPLOYEE WHERE employee_id=? FOR UPDATE',[$parent])->fetch();
                if (!$row) reject(422,'Select an existing supervisor.');
                $parent=$row['supervisor_id'];
            }
            $roles=$in['roles']??null;
            if (!is_array($roles) || !$roles) reject(422,'Select at least one qualified role.');
            $roles=array_unique(array_map('positiveId',$roles));$old=array_map('intval',array_column($r,'role_id'));
            foreach(array_diff($roles,$old) as $role) {
                $roleName=query($pdo,'SELECT role_name FROM JOB_ROLE WHERE role_id=?',[$role])->fetchColumn();
                if (!$roleName || (!$isGM && in_array($roleName,['General Manager','Shift Supervisor'],true))) reject(403,'This role cannot be assigned by this manager.');
                query($pdo,'INSERT INTO EMPLOYEE_ROLE(employee_id,role_id) VALUES(?,?)',[$id,$role]);
            }
            foreach(array_diff($old,$roles) as $role) {
                if (query($pdo,'SELECT 1 FROM SHIFT WHERE employee_id=? AND role_id=? LIMIT 1',[$id,$role])->fetchColumn()) reject(409,'A recorded shift still requires this qualification.');
                query($pdo,'DELETE FROM EMPLOYEE_ROLE WHERE employee_id=? AND role_id=?',[$id,$role]);
            }
            query($pdo,'UPDATE EMPLOYEE SET employee_name=?,employment_status=?,supervisor_id=? WHERE employee_id=?',[$name,$status,$supervisor,$id]);
            query($pdo,'UPDATE USER_ACCOUNT SET account_status=? WHERE account_id=?',[$status==='Active'?'ACTIVE':'INACTIVE',$emp]);
            break;
        case 'assignment':
            $id=positiveId($id);$station=positiveId($in['station']??null);
            if (!query($pdo,'SELECT 1 FROM PREP_STATION WHERE station_id=?',[$station])->fetchColumn()) reject(422,'Choose an existing preparation station.');
            if (!query($pdo,"SELECT 1 FROM EMPLOYEE_ROLE er JOIN JOB_ROLE j ON er.role_id=j.role_id JOIN EMPLOYEE e ON er.employee_id=e.employee_id
                WHERE e.employee_id=? AND e.employment_status='Active' AND j.role_name IN ('Line Cook','Pastry Chef','Bartender','General Manager','Shift Supervisor')",[$id])->fetchColumn()) reject(422,'Choose a qualified kitchen employee.');
            if (($in['assigned']??false)===true) query($pdo,'INSERT IGNORE INTO SmartDineWeb.kitchen_assignment VALUES(?,?)',[$id,$station]);
            else query($pdo,'DELETE FROM SmartDineWeb.kitchen_assignment WHERE employee_id=? AND station_id=?',[$id,$station]);
            break;
        case 'table':
            $id=positiveId($id);$capacity=positiveId($in['capacity']??null);$condition=choice($in['condition']??null,['Good','Needs maintenance']);
            if (!query($pdo,'SELECT table_id FROM RESTAURANT_TABLE WHERE table_id=? FOR UPDATE',[$id])->fetchColumn()) reject(404,'Table not found.');
            $party=query($pdo,'SELECT guest_count FROM DINING_SESSION WHERE active_table_guard=?',[$id])->fetchColumn();
            if ($party && $capacity<(int)$party) reject(409,'Capacity is below the number of seated guests.');
            query($pdo,'UPDATE RESTAURANT_TABLE SET capacity=?,maintenance_status=? WHERE table_id=?',[$capacity,$condition,$id]);
            break;
        case 'slot':
            $time=requiredText($in,'time',8);
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::00)?$/D',$time)) reject(422,'Enter a valid service time.');
            $capacity=filter_var($in['capacity']??null,FILTER_VALIDATE_INT);
            if ($capacity===false || $capacity<0 || $capacity>10000) reject(422,'Choose a capacity from 0 to 10,000 guests.');
            $found=query($pdo,'SELECT service_time FROM SmartDineWeb.booking_slot WHERE service_time=? FOR UPDATE',[$time])->fetchColumn();
            if ($found!==false) query($pdo,'UPDATE SmartDineWeb.booking_slot SET capacity=? WHERE service_time=?',[$capacity,$time]);
            else query($pdo,'INSERT INTO SmartDineWeb.booking_slot(service_time,capacity) VALUES(?,?)',[$time,$capacity]);
            break;
        case 'member':
            $id=positiveId($id);$status=choice($in['status']??null,['Active','Suspended','Inactive']);
            query($pdo,'UPDATE MEMBERSHIP SET member_status=? WHERE membership_id=?',[$status,$id]);break;
        }
        return ['saved'=>true,'id'=>$id];
    });
}
