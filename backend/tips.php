<?php
declare(strict_types=1);

function pools(): array {
    identity('manager');$pdo=db('sd_manager');$page=pageNumber();$id=field($_GET,'id',20);
    $sql='SELECT listed.*, (listed.pool_total>listed.allocated AND listed.period_end<=NOW() AND EXISTS(
        SELECT 1 FROM TIME_ENTRY t JOIN SHIFT s ON s.shift_id=t.shift_id WHERE s.role_id IN (3,6) AND t.clock_in<listed.period_end
        AND t.clock_out>listed.period_start AND TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)>60*t.break_minutes)) allocatable
        FROM (SELECT p.*,COALESCE((SELECT SUM(a.amount) FROM TIP_ALLOCATION a WHERE a.pool_id=p.pool_id),0) allocated
        FROM TIP_POOL p'.($id===''?'':' WHERE p.pool_id=?').' ORDER BY p.period_end DESC,p.pool_id DESC LIMIT 21 OFFSET '.(($page-1)*20);
    $data=query($pdo,$sql.') listed ORDER BY listed.period_end DESC,listed.pool_id DESC',$id===''?[]:[lookupNumber($id)])->fetchAll();
    return ['pools'=>array_slice($data,0,20),'more'=>count($data)>20];
}
function poolData(PDO $pdo,int $id,bool $lock=false): array {
    $pool=query($pdo,'SELECT *,NOW()>=period_end ended FROM TIP_POOL WHERE pool_id=?'.($lock?' FOR UPDATE':''),[$id])->fetch();
    if (!$pool) reject(404,'Tip pool not found.');
    $basis=query($pdo,'SELECT t.employee_id,e.employee_name,GROUP_CONCAT(DISTINCT j.role_name ORDER BY j.role_name) roles,
        ROUND(SUM((TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)-60*t.break_minutes)/60 *
        TIMESTAMPDIFF(SECOND,GREATEST(t.clock_in,?),LEAST(t.clock_out,?))/TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)),6) minutes
        FROM TIME_ENTRY t JOIN SHIFT s ON s.shift_id=t.shift_id JOIN JOB_ROLE j ON j.role_id=s.role_id JOIN EMPLOYEE e ON e.employee_id=t.employee_id
        WHERE s.role_id IN (3,6) AND t.clock_out IS NOT NULL AND t.clock_in<? AND t.clock_out>?
        AND TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)>60*t.break_minutes GROUP BY t.employee_id,e.employee_name ORDER BY t.employee_id',
        [$pool['period_start'],$pool['period_end'],$pool['period_end'],$pool['period_start']])->fetchAll();
    $allocations=query($pdo,'SELECT a.allocation_id,a.employee_id,a.amount,a.allocated_at,e.employee_name,b.weighted_minutes,b.total_minutes,b.pool_remainder
        FROM TIP_ALLOCATION a JOIN EMPLOYEE e ON e.employee_id=a.employee_id LEFT JOIN SmartDineWeb.tip_basis b ON b.allocation_id=a.allocation_id
        WHERE a.pool_id=? ORDER BY a.allocation_id',[$id])->fetchAll();
    $remaining=cents($pool['pool_total'])-array_sum(array_map(fn($a)=>cents($a['amount']),$allocations));
    return compact('pool','basis','allocations','remaining');
}
function poolDetail(): array {
    identity('manager');$pdo=db('sd_manager');$id=positiveId($_GET['id']??null);
    $data=poolData($pdo,$id);
    $data['payments']=query($pdo,"SELECT payment_id,order_id,method,tip_amount FROM PAYMENT WHERE pool_id=? AND payment_status='SUCCESS' ORDER BY payment_id",[$id])->fetchAll();
    return $data;
}
function allocatePool(array $in): array {
    identity('manager');$pdo=db('sd_manager');$id=positiveId($in['id']??null);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return transaction($pdo,function() use($pdo,$id){
        ['pool'=>$pool,'basis'=>$basis,'remaining'=>$remaining]=poolData($pdo,$id,true);
        if (!$pool['ended']) reject(409,'The service period is still open.');
        if (!$remaining) return ['posted'=>0,'amount'=>'0.00'];
        $total=array_sum(array_column($basis,'minutes'));
        if ($total<=0 || $remaining<0) reject(409,'No eligible completed service time or allocatable balance.');
        $shares=[];$assigned=0;
        foreach ($basis as $worker) {
            $raw=$remaining*(float)$worker['minutes']/$total;$whole=(int)floor($raw);
            $shares[]=['id'=>(int)$worker['employee_id'],'minutes'=>$worker['minutes'],'cents'=>$whole,'fraction'=>$raw-$whole];$assigned+=$whole;
        }
        usort($shares,fn($a,$b)=>($b['fraction']<=>$a['fraction'])?:($a['id']<=>$b['id']));
        for ($i=0;$i<$remaining-$assigned;$i++) $shares[$i]['cents']++;
        $posted=0;
        foreach ($shares as $share) {
            if (!$share['cents']) continue;
            query($pdo,'INSERT INTO TIP_ALLOCATION(pool_id,employee_id,amount) VALUES(?,?,?)',[$id,$share['id'],cash($share['cents'])]);
            query($pdo,'INSERT INTO SmartDineWeb.tip_basis(allocation_id,weighted_minutes,total_minutes,pool_remainder) VALUES(?,?,?,?)',
                [$pdo->lastInsertId(),$share['minutes'],$total,cash($remaining)]);
            $posted++;
        }
        return ['posted'=>$posted,'amount'=>cash($remaining)];
    });
}
