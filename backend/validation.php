<?php
declare(strict_types=1);

function choice(mixed $value, array $allowed): string {
    if (!in_array($value,$allowed,true)) reject(422,'Choose one of the available options.');
    return $value;
}
function requiredText(array $input,string $key,int $limit=120): string {
    $text=field($input,$key,$limit);
    if ($text==='') reject(422,'Please complete all required fields.');
    return $text;
}
function requestKey(array $input): string {
    $key=field($input,'requestId',36);
    if (!preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$key)) reject(422,'Refresh the form and try again.');
    return $key;
}
function cents(mixed $value): int {
    if (!is_scalar($value) || !preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D',(string)$value,$m)) reject(422,'Enter a valid amount with up to two decimal places.');
    return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
}
function cash(int $cents): string { return sprintf('%d.%02d',intdiv($cents,100),$cents%100); }
function pageNumber(): int { return positiveId($_GET['page']??1); }
function lookupNumber(string $value): int {
    if (!preg_match('/^#?([0-9]{1,10})$/D',trim($value),$digits)) reject(422,'Enter a positive number, optionally starting with #.');
    return positiveId(ltrim($digits[1],'0'));
}
function guestId(): ?int { return ($_SESSION['identity']['role']??'')==='guest' ? identity('guest')['id'] : null; }
function visitAccess(?int $owner,int $visit): bool {
    return ($owner!==null && $owner===guestId()) || isset($_SESSION['seenVisits'][$visit]) ||
        in_array($visit,$_SESSION['tableVisits']??[],true);
}
function dayValue(string $value): string {
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if (!$date || $date->format('Y-m-d')!==$value) reject(422,'Enter a valid date.');
    return $value;
}
