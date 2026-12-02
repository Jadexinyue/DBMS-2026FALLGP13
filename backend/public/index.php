<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../accounts.php';

$uri=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$path=str_starts_with($uri,appBase())?substr($uri,strlen(appBase())):null;
try { $user=sessionUser(); } catch(Throwable $error) {http_response_code(503);exit('The local restaurant database is unavailable.');}
$page = in_array($path,['','index.php'],true)?'index':substr($path??'',0,-5);
$pages = ['index','auth','waitlist','reservations','host','qr-order','kitchen','server','cashier','customer-center',
          'staff-profile','manager-dashboard','manager-ops','manager-tips'];
if (!in_array($page,$pages,true) || !in_array($path,['','index.php',$page.'.html'],true)) {
    http_response_code(404);
    exit('Page not found.');
}
$protected=['host'=>'host','kitchen'=>'kitchen','server'=>'server','staff-profile'=>'staff','manager-ops'=>'manager',
    'manager-dashboard'=>'manager','manager-tips'=>'manager'];
if ($page==='cashier' && !in_array($_GET['mode']??'staff',['self','history'],true)) {
    $protected[$page]=($_GET['mode']??'')==='receipt'?'staff':'checkout';
}
$need=$protected[$page]??null;
$login=$page==='reservations'?'auth.html?next=reservations':'';
if ($need) {
    $args=['role'=>'staff','next'=>$need];
    if (in_array($page,['manager-ops','manager-tips','cashier'],true)) {
        $args['view']=$page;
        if ($page==='cashier' && ($_GET['mode']??'')==='receipt') $args['mode']='receipt';
        foreach (['id','order'] as $key) if (isset($_GET[$key]) && is_string($_GET[$key]) && ctype_digit($_GET[$key])) $args[$key]=$_GET[$key];
    }
    $login='auth.html?'.http_build_query($args);
}
if (($page==='reservations' && ($user['role']??'')!=='guest') || ($need && !in_array($need,$user['workspaces']??[$user['role']??''],true))) {
    header('Location: '.appBase().$login);
    exit;
}
// Share the actual Pages markup. Only Apache supplies database-backed controllers.
$template = file_get_contents(__DIR__ . '/../../docs/' . $page . '.html');
$marker = '<script src="assets/js/sql-seed.js"></script>';
$end = strpos($template, $marker);
if ($end === false) {
    http_response_code(500);
    exit('Page template is unavailable.');
}
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$markup=str_replace('type="submit"','type="submit" disabled data-await-handler',substr($template,0,$end));
if (in_array($page, ['manager-ops', 'server', 'kitchen'], true)) {
    $staffStyles = file_get_contents(__DIR__ . '/../staff-menu.css');
    $markup = str_replace('</head>', "<style>\n" . $staffStyles . "\n</style></head>", $markup);
}
if ($login!=='') $markup=str_replace('</head>','<meta name="smartdine-login" content="'.htmlspecialchars($login,ENT_QUOTES).'"></head>',$markup);
echo $markup, '<script type="module" src="', $page, '.js"></script></body></html>';
