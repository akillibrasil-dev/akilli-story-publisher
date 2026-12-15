<?php
if (!defined('ABSPATH')) exit;
function aksp_table(){global $wpdb;return $wpdb->prefix.'aksp_jobs';}
function aksp_install(){
    global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $table=aksp_table();$collate=$wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        post_id bigint unsigned NOT NULL,
        platform varchar(16) NOT NULL,
        manual tinyint unsigned NOT NULL DEFAULT 0,
        target_id varchar(32) NOT NULL,
        image_url text NOT NULL,
        image_name varchar(80) NOT NULL,
        status varchar(24) NOT NULL DEFAULT 'queued',
        stage varchar(24) NOT NULL DEFAULT 'prepare',
        remote_id varchar(100) NOT NULL DEFAULT '',
        published_id varchar(100) NOT NULL DEFAULT '',
        attempts int unsigned NOT NULL DEFAULT 0,
        next_at datetime NOT NULL,
        locked_at datetime DEFAULT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        error text NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY post_platform_target (post_id,platform,target_id),
        KEY due (status,next_at)
    ) $collate;");
    if($wpdb->get_var("SHOW COLUMNS FROM $table LIKE 'manual'")==='manual')update_option('aksp_schema_version','1',false);
    if (!wp_next_scheduled('aksp_tick')) wp_schedule_event(time()+60,'aksp_minute','aksp_tick');
}
function aksp_upgrade_schema(){if(get_option('aksp_schema_version','')!=='1')aksp_install();}
function aksp_deactivate(){wp_clear_scheduled_hook('aksp_tick');if(function_exists('as_unschedule_all_actions'))as_unschedule_all_actions('aksp_job',null,'aksp');}
function aksp_config(){return wp_parse_args(get_option('aksp_config',[]),[
    'app_id'=>'1506539578092805','config_id'=>'1144404168487287','version'=>'v27.0',
    'page_id'=>'897754133579178','ig_id'=>'17841406776595764','hosts'=>'','secret'=>'','enabled'=>0
]);}
function aksp_secret_key(){return hash('sha256',wp_salt('auth').'|'.wp_salt('secure_auth').'|aksp-v1',true);}
function aksp_seal(string $value):string{
    if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException('Extensão Sodium necessária.');
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox($value,$nonce,aksp_secret_key()));
}
function aksp_open(string $value):string{
    if($value===''||!function_exists('sodium_crypto_secretbox_open'))return '';
    $raw=base64_decode($value,true);if($raw===false||strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)return '';
    $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),aksp_secret_key());
    return $plain===false?'':$plain;
}
function aksp_app_secret(){return defined('AKSP_META_APP_SECRET')?(string)AKSP_META_APP_SECRET:aksp_open(aksp_config()['secret']);}
function aksp_connection(){return get_option('aksp_connection',[]);}
function aksp_now(){return gmdate('Y-m-d H:i:s');}
function aksp_callback(){return rest_url('akilli-story/v1/oauth/callback');}
function aksp_id($v){return is_string($v)&&preg_match('/^[0-9]{1,32}$/D',$v);}
function aksp_valid_version($v){return is_string($v)&&preg_match('/^v[0-9]{1,3}\.0$/D',$v);}
function aksp_valid_image($bytes){
    if(!is_string($bytes)||strlen($bytes)>8*1024*1024||strlen($bytes)<4)return false;
    $info=@getimagesizefromstring($bytes);
    return $info!==false&&$info[2]===IMAGETYPE_JPEG&&$info[0]===1080&&$info[1]===1920;
}
function aksp_host_allowed($url){
    $p=wp_parse_url($url);if(!is_array($p)||strtolower($p['scheme']??'')!=='https'||empty($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||(isset($p['port'])&&(int)$p['port']!==443))return false;
    $hosts=preg_split('/[\s,]+/',strtolower(aksp_config()['hosts']),-1,PREG_SPLIT_NO_EMPTY);
    $hosts[]=strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST));
    return in_array(strtolower($p['host']),$hosts,true);
}
function aksp_image_dir(){ $u=wp_upload_dir();return ['path'=>trailingslashit($u['basedir']).'akilli-stories','url'=>trailingslashit($u['baseurl']).'akilli-stories']; }
function aksp_image_store($url){
    if(!is_string($url)||strlen($url)>2048||!aksp_host_allowed($url))return new WP_Error('aksp_image_host','Use HTTPS e um domínio autorizado.',['status'=>400]);
    $res=wp_safe_remote_get($url,['timeout'=>20,'redirection'=>0,'limit_response_size'=>8*1024*1024+1]);
    if(is_wp_error($res)||wp_remote_retrieve_response_code($res)!==200)return new WP_Error('aksp_image_fetch','Não foi possível obter a imagem pública.',['status'=>422]);
    return aksp_image_store_bytes(wp_remote_retrieve_body($res));
}
function aksp_image_store_bytes($bytes){
    if(!aksp_valid_image($bytes))return new WP_Error('aksp_image_format','A imagem deve ser JPEG 1080 × 1920, até 8 MiB.',['status'=>422]);
    $d=aksp_image_dir();if(!wp_mkdir_p($d['path']))return new WP_Error('aksp_disk','Diretório de imagens indisponível.',['status'=>500]);
    $name=bin2hex(random_bytes(24)).'.jpg';$file=$d['path'].'/'.$name;
    if(file_put_contents($file,$bytes,LOCK_EX)!==strlen($bytes)){@unlink($file);return new WP_Error('aksp_disk','Falha ao salvar imagem.',['status'=>500]);}
    return ['name'=>$name,'url'=>$d['url'].'/'.$name];
}
function aksp_remove_image($name){if(is_string($name)&&preg_match('/^[a-f0-9]{48}\.jpg$/D',$name)){ $d=aksp_image_dir();@unlink($d['path'].'/'.$name);}}
function aksp_admin_url(){return admin_url('admin.php?page=aksp');}
function aksp_notice($msg){set_transient('aksp_notice_'.get_current_user_id(),$msg,120);wp_safe_redirect(aksp_admin_url());exit;}
