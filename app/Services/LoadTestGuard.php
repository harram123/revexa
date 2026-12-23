<?php
namespace App\Services;

/** Load fixtures must never be written into the application's normal database. */
final class LoadTestGuard
{
    public static function allowed():bool
    {
        if(!config('crm.load_test',false)||!app()->environment(['local','testing']))return false;
        $host=parse_url((string)config('app.url'),PHP_URL_HOST);
        if(!in_array($host,['localhost','127.0.0.1'],true))return false;
        $name=config('database.default');$db=config('database.connections.'.$name,[]);
        if(!is_array($db)||!empty($db['url']))return false;
        if(($db['driver']??null)==='sqlite'){
            $path=realpath((string)($db['database']??''));$dir=realpath(database_path());
            return $path!==false&&$dir!==false&&dirname($path)===$dir&&basename($path)==='crm-loadtest.sqlite';
        }
        return in_array($db['driver']??null,['mysql','mariadb'],true)
            &&in_array($db['host']??null,['localhost','127.0.0.1'],true)
            &&preg_match('/^crm_loadtest(?:_[a-z0-9_]+)?$/D',(string)($db['database']??''))===1
            &&empty($db['read'])&&empty($db['write'])&&empty($db['unix_socket']);
    }
}
