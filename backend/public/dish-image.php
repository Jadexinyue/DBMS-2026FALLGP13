<?php
declare(strict_types=1);
require __DIR__.'/../bootstrap.php';
session_write_close();
try {
    $data=query(db('sd_guest'),'SELECT item_image FROM MENU_ITEM WHERE menu_item_id=?',[positiveId($_GET['id']??null)])->fetchColumn();
    if (!$data) { http_response_code(404); exit; }
    $type=substr($data,0,4)==='RIFF' && substr($data,8,4)==='WEBP' ? 'image/webp' :
        (str_starts_with($data,"\x89PNG")?'image/png':(str_starts_with($data,"\xff\xd8\xff")?'image/jpeg':null));
    if (!$type) { http_response_code(415); exit; }
    $tag='"'.hash('sha256',$data).'"';
    header('Cache-Control: public, no-cache'); header('ETag: '.$tag);
    if (($_SERVER['HTTP_IF_NONE_MATCH']??'')===$tag) { http_response_code(304); exit; }
    header('Content-Type: '.$type); echo $data;
} catch (RequestError $e) { http_response_code($e->getCode()); }
catch (Throwable $e) { http_response_code(503); }
