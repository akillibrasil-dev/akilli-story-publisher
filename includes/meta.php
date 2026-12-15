<?php
if(!defined('ABSPATH'))exit;
class AKSP_Meta_Error extends RuntimeException{
    public bool $transient;public bool $ambiguous;
    public function __construct($message,$transient=false,$ambiguous=false){parent::__construct($message);$this->transient=$transient;$this->ambiguous=$ambiguous;}
}
function aksp_graph($method,$path,$params=[],$token=''){
    $c=aksp_config();if(!aksp_valid_version($c['version'])||!preg_match('~^[a-zA-Z0-9_/]+$~D',$path))throw new AKSP_Meta_Error('Configuração Graph inválida.');
    $url='https://graph.facebook.com/'.$c['version'].'/'.$path;
    $args=['method'=>$method,'timeout'=>25,'redirection'=>0,'headers'=>['Accept'=>'application/json']];
    if($token!==''){
        $args['headers']['Authorization']='Bearer '.$token;
        $secret=aksp_app_secret();if($secret!=='')$params['appsecret_proof']=hash_hmac('sha256',$token,$secret);
    }
    if($method==='GET')$url=add_query_arg($params,$url);else $args['body']=$params;
    $res=wp_remote_request($url,$args);
    if(is_wp_error($res))throw new AKSP_Meta_Error('Falha de transporte Graph; consulte a conectividade.',true,true);
    $http=wp_remote_retrieve_response_code($res);$data=json_decode(wp_remote_retrieve_body($res),true);
    if(!is_array($data))throw new AKSP_Meta_Error('Resposta Graph inválida (HTTP '.(int)$http.').',true,true);
    if(isset($data['error'])||$http<200||$http>=300){
        $e=$data['error']??[];$code=(int)($e['code']??0);$sub=(int)($e['error_subcode']??0);
        $retry=$http===429||$http>=500||!empty($e['is_transient'])||in_array($code,[1,2,4,17,32,613,80002],true);
        $trace=preg_replace('/[^a-zA-Z0-9_-]/','',(string)($e['fbtrace_id']??''));
        throw new AKSP_Meta_Error("Graph HTTP $http; código $code/$sub; trace ".substr($trace,0,80),$retry,$http>=500||!isset($data['error']));
    }
    return $data;
}
function aksp_connect(){
    if(!current_user_can('manage_options'))wp_die('Acesso negado.',403);check_admin_referer('aksp_connect');
    $c=aksp_config();if(!aksp_id($c['app_id'])||!aksp_id($c['config_id'])||!aksp_valid_version($c['version'])||aksp_app_secret()===''||!function_exists('sodium_crypto_secretbox')||!str_starts_with(aksp_callback(),'https://'))aksp_notice('Configure App ID, Config ID, App Secret, Sodium e HTTPS primeiro.');
    $state=bin2hex(random_bytes(32));set_transient('aksp_oauth_'.hash('sha256',$state),['uid'=>get_current_user_id(),'config'=>hash('sha256',wp_json_encode($c))],600);
    $url=add_query_arg(['client_id'=>$c['app_id'],'config_id'=>$c['config_id'],'redirect_uri'=>aksp_callback(),'response_type'=>'code','override_default_response_type'=>'true','state'=>$state],'https://www.facebook.com/'.$c['version'].'/dialog/oauth');
    wp_redirect($url);exit;
}
function aksp_oauth_callback(WP_REST_Request $r){
    nocache_headers();header("Referrer-Policy: no-referrer");
    $state=$r->get_param('state');if(!is_string($state)||!preg_match('/^[a-f0-9]{64}$/D',$state))return new WP_Error('aksp_state','Estado OAuth inválido.',['status'=>403]);
    $key='aksp_oauth_'.hash('sha256',$state);$saved=get_transient($key);
    $uid=wp_validate_auth_cookie('','logged_in');$c=aksp_config();
    if(!$saved||!$uid||(int)$saved['uid']!==(int)$uid||!user_can($uid,'manage_options')||!hash_equals($saved['config'],hash('sha256',wp_json_encode($c))))return new WP_Error('aksp_state','Sessão OAuth inválida ou expirada.',['status'=>403]);
    delete_transient($key);wp_set_current_user($uid);
    $code=$r->get_param('code');if(!is_string($code)||$code==='')aksp_notice('Autorização Meta cancelada ou não concedida.');
    try{
        $secret=aksp_app_secret();$short=aksp_graph('GET','oauth/access_token',['client_id'=>$c['app_id'],'client_secret'=>$secret,'redirect_uri'=>aksp_callback(),'code'=>$code]);
        if(empty($short['access_token']))throw new AKSP_Meta_Error('Token não retornado.');
        $long=aksp_graph('GET','oauth/access_token',['grant_type'=>'fb_exchange_token','client_id'=>$c['app_id'],'client_secret'=>$secret,'fb_exchange_token'=>$short['access_token']]);
        $token=$long['access_token']??'';if(!$token)throw new AKSP_Meta_Error('Token de longa duração não retornado.');
        // Consultar a página especificada diretamente evita seleção de ativos errada.
        $page=aksp_graph('GET',$c['page_id'],['fields'=>'id,name,access_token,instagram_business_account{id,username}'],$token);
        if(($page['id']??'')!==$c['page_id']||empty($page['access_token']))throw new AKSP_Meta_Error('Página configurada não autorizada.');
        $ig=$page['instagram_business_account']??[];
        if(($ig['id']??'')!==$c['ig_id'])throw new AKSP_Meta_Error('Instagram vinculado não corresponde ao ID configurado.');
        $page_token=$page['access_token'];
        $me=aksp_graph('GET',$c['page_id'],['fields'=>'id,can_post'],$page_token);
        if(empty($me['can_post']))throw new AKSP_Meta_Error('A Página não permite publicação.');
        aksp_graph('GET',$c['ig_id'],['fields'=>'id,username'],$page_token);
        $connection=['page_id'=>$c['page_id'],'ig_id'=>$c['ig_id'],'page_name'=>sanitize_text_field($page['name']??''),'ig_name'=>sanitize_text_field($ig['username']??''),'token'=>aksp_seal($page_token),'connected_at'=>aksp_now()];
        update_option('aksp_connection',$connection,false);
        aksp_notice('Conexão estabelecida. Confirme Instagram Business e execute teste controlado antes da produção.');
    }catch(Throwable $e){aksp_notice('OAuth não concluído: '.($e instanceof AKSP_Meta_Error?$e->getMessage():'erro interno de configuração.'));}
}
function aksp_disconnect(){if(!current_user_can('manage_options'))wp_die('Acesso negado.',403);check_admin_referer('aksp_disconnect');delete_option('aksp_connection');$c=aksp_config();$c['enabled']=0;update_option('aksp_config',$c,false);aksp_notice('Conexão local removida. Revogue também a integração no painel da Meta, se desejado.');}
