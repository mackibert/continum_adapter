<?php
require_once __DIR__.'/config.php';
requireModule('mitglieder');
require_once __DIR__.'/bc_member_lookup.php';
require_once __DIR__.'/bc_contact_search.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$q=trim((string)($_GET['q']??''));
$field=(string)($_GET['field']??'all');
if ($q==='' || strlen($q)>500 || !in_array($field,['all','id','userid','email','firstname','lastname','city','zipcode'],true)) {
    http_response_code(400); echo json_encode(['error'=>'Ungültige BC-Suche.']); exit;
}
session_write_close();
$bc=bcContactLiveSearch($q,$field);
ob_start();require __DIR__.'/bc_contact_search_view.php';$html=ob_get_clean();
echo json_encode(['html'=>$html],JSON_INVALID_UTF8_SUBSTITUTE);
