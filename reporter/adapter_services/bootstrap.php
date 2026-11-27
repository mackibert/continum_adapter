<?php
declare(strict_types=1);
// Shared API/CLI bootstrap, deliberately without DHSADMIN session startup.
if (!defined('DHS_API_REQUEST')) define('DHS_API_REQUEST',true);
require_once dirname(__DIR__).'/config.php';
foreach (['Http','Jwt','Store','Auth','Mime','Outbox','Shop','Consultation','Application','Monitoring','Kernel'] as $class) require_once __DIR__.'/src/'.$class.'.php';

function adapterApplication(): \Dhs\Rest\Application {
    require_once dirname(__DIR__).'/bc_member_lookup.php';
    $store=new \Dhs\Rest\Store(getDb());
    $jwt=new \Dhs\Rest\Jwt(env('REST_JWT_SECRET'));
    $auth=new \Dhs\Rest\Auth($store,$jwt,static function(array $user): array {
        return bcmlLookup(\Dhs\Rest\Auth::cleanEmail($user),\Dhs\Rest\Auth::memberNumber($user));
    },[
        'legacy_password_login'=>env('REST_LEGACY_PASSWORD_LOGIN','0')==='1',
        'callback_origins'=>array_values(array_filter(array_map('trim',explode(',',env('REST_CALLBACK_ORIGINS','https://herzstiftung.de,https://www.herzstiftung.de'))))),
    ]);
    return new \Dhs\Rest\Application($store,$auth,['upload_dir'=>env('REST_UPLOAD_DIR',env('SS_FILES_DIR','/data/app/dhs_adapter/files')),'change_recipient'=>env('REST_CHANGE_RECIPIENT'),'mail_from'=>env('SMTP_FROM','info@herzstiftung.de')]);
}
