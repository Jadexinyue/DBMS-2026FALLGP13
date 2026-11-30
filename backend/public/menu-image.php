<?php
declare(strict_types=1);
require __DIR__.'/../bootstrap.php';
require __DIR__.'/../accounts.php';
header('Content-Type: application/json; charset=utf-8');
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST') reject(405,'Use the image upload form.');
    identity('manager');
    if (!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??'')) reject(403,'Refresh the form before uploading.');
    $id=positiveId($_POST['id']??null);$file=$_FILES['image']??null;
    if (!is_array($file) || $file['error']!==UPLOAD_ERR_OK || $file['size']>2*1024*1024 || !is_uploaded_file($file['tmp_name'])) reject(422,'Choose an image up to 2 MB.');
    $info=getimagesize($file['tmp_name']);
    if (!$info || !in_array($info['mime'],['image/webp','image/jpeg','image/png'],true)) reject(422,'Choose a PNG, JPEG or WebP image.');
    $pdo=db('sd_manager');
    if (!query($pdo,'SELECT 1 FROM MENU_ITEM WHERE menu_item_id=?',[$id])->fetchColumn()) reject(404,'Dish not found.');
    query($pdo,'UPDATE MENU_ITEM SET item_image=? WHERE menu_item_id=?',[file_get_contents($file['tmp_name']),$id]);
    echo json_encode(['saved'=>true]);
} catch(RequestError $e) {http_response_code($e->getCode());echo json_encode(['error'=>$e->getMessage()]);}
catch(Throwable $e){http_response_code(503);echo json_encode(['error'=>'The image could not be saved.']);}
