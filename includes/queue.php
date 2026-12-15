<?php
if(!defined('ABSPATH'))exit;
function aksp_routes(){
    register_rest_route('akilli-story/v1','/publish',['methods'=>'POST','callback'=>'aksp_enqueue','permission_callback'=>function($r){$id=absint($r->get_param('post_id'));return $id&&current_user_can('publish_posts')&&current_user_can('edit_post',$id); }]);
    register_rest_route('akilli-story/v1','/jobs/(?P<id>\d+)',['methods'=>'GET','callback'=>'aksp_job_status','permission_callback'=>function($r){$j=aksp_get_job((int)$r['id']);return $j&&current_user_can('publish_posts')&&current_user_can('edit_post',(int)$j->post_id);}]);
    register_rest_route('akilli-story/v1','/oauth/callback',['methods'=>'GET','callback'=>'aksp_oauth_callback','permission_callback'=>'__return_true']);
}
function aksp_get_job($id){global $wpdb;$t=aksp_table();return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id));}
function aksp_public_job($j){return ['id'=>(int)$j->id,'post_id'=>(int)$j->post_id,'platform'=>$j->platform,'source'=>!empty($j->manual)?'manual':'rest','target_id'=>$j->target_id,'status'=>$j->status,'stage'=>$j->stage,'attempts'=>(int)$j->attempts,'published_id'=>$j->published_id,'next_at'=>$j->next_at,'updated_at'=>$j->updated_at,'error'=>$j->error];}
function aksp_job_status($r){$j=aksp_get_job((int)$r['id']);return $j?rest_ensure_response(aksp_public_job($j)):new WP_Error('not_found','Tarefa inexistente.',['status'=>404]);}
function aksp_existing($post,$platform,$target){global $wpdb;$t=aksp_table();return $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE post_id=%d AND platform=%s AND target_id=%s",$post,$platform,$target));}
function aksp_enqueue(WP_REST_Request $r){return aksp_enqueue_internal($r,false);}
// Manual mode is only set by the server-side administrator handler, never by REST parameters.
function aksp_enqueue_internal(WP_REST_Request $r,bool $manual=false,?string $bytes=null){
    global $wpdb;$c=aksp_config();$conn=aksp_connection();$id=absint($r->get_param('post_id'));
    if($manual&&(!current_user_can('manage_options')||!current_user_can('publish_posts')||!current_user_can('edit_post',$id)))return new WP_Error('aksp_forbidden','Acesso negado.',['status'=>403]);
    if(get_post_type($id)!=='post'||get_post_status($id)!=='publish')return new WP_Error('aksp_post','Somente artigos publicados.',['status'=>409]);
    if((!$manual&&!$c['enabled'])||empty($conn['token'])||($conn['page_id']??'')!==$c['page_id']||($conn['ig_id']??'')!==$c['ig_id'])return new WP_Error('aksp_disabled','Publicação desativada ou conta não conectada.',['status'=>409]);
    $platforms=$r->get_param('platforms');if(!is_array($platforms)||!$platforms||count($platforms)>2||array_filter($platforms,fn($v)=>!is_string($v)||!in_array($v,['instagram','facebook'],true)))return new WP_Error('aksp_platform','Selecione instagram e/ou facebook.',['status'=>400]);
    $platforms=array_unique($platforms);$jobs=[];$missing=[];
    foreach($platforms as $p){$target=$p==='instagram'?$c['ig_id']:$c['page_id'];$old=aksp_existing($id,$p,$target);if($old)$jobs[]=aksp_public_job($old);else $missing[$p]=$target;}
    if(!$missing)return new WP_REST_Response(['jobs'=>$jobs,'duplicate'=>true],200);
    $when=time();$now=$r->get_param('publish_now');if($now===false){$scheduled=$r->get_param('scheduled_at');$when=is_string($scheduled)?strtotime($scheduled):false;if(!$when||$when<time()||$when>time()+7*DAY_IN_SECONDS)return new WP_Error('aksp_schedule','Agende até 7 dias, com data ISO 8601.',['status'=>400]);}
    elseif($now!==null&&$now!==true)return new WP_Error('aksp_schedule','publish_now deve ser booleano.',['status'=>400]);
    $image=$manual?aksp_image_store_bytes($bytes):aksp_image_store($r->get_param('story_image_url'));if(is_wp_error($image))return $image;
    $t=aksp_table();$added=0;$errors=[];
    foreach($missing as $p=>$target){
        $ok=$wpdb->query($wpdb->prepare("INSERT INTO $t (post_id,platform,manual,target_id,image_url,image_name,status,stage,next_at,created_at,updated_at,error) VALUES (%d,%s,%d,%s,%s,%s,'queued','prepare',%s,%s,%s,'') ON DUPLICATE KEY UPDATE id=id",$id,$p,(int)$manual,$target,$image['url'],$image['name'],gmdate('Y-m-d H:i:s',$when),aksp_now(),aksp_now()));
        $job=aksp_existing($id,$p,$target);if(!$job){$errors[]=$p;continue;}
        if($ok===1){$added++;aksp_schedule((int)$job->id,$when);}
        $jobs[]=aksp_public_job($job);
    }
    if(!$added)aksp_remove_image($image['name']);
    return new WP_REST_Response(['jobs'=>$jobs,'failed_to_queue'=>$errors],$errors?503:202);
}
function aksp_schedule($id,$at){if(function_exists('as_schedule_single_action')&&did_action('action_scheduler_init'))as_schedule_single_action($at,'aksp_job',[$id],'aksp',true);}
function aksp_update($id,$data){global $wpdb;$data['updated_at']=aksp_now();return $wpdb->update(aksp_table(),$data,['id'=>$id]);}
function aksp_must_update($id,$data){if(aksp_update($id,$data)===false)throw new RuntimeException('Falha de persistência.');}
function aksp_worker(){
    global $wpdb;$t=aksp_table();$stale=gmdate('Y-m-d H:i:s',time()-600);$now=aksp_now();
    // Uma operação final de resultado incerto nunca é repetida automaticamente.
    $wpdb->query($wpdb->prepare("UPDATE $t SET status='uncertain',error='Worker interrompido na publicação; verifique a rede antes de qualquer nova tentativa.',locked_at=NULL,updated_at=%s WHERE status='running' AND stage='publishing' AND locked_at<%s",$now,$stale));
    $wpdb->query($wpdb->prepare("UPDATE $t SET status='queued',locked_at=NULL,updated_at=%s WHERE status='running' AND stage<>'publishing' AND locked_at<%s",$now,$stale));
    $scope=aksp_config()['enabled']?'':' AND manual=1';
    $ids=$wpdb->get_col($wpdb->prepare("SELECT id FROM $t WHERE status='queued' AND next_at<=%s$scope ORDER BY next_at,id LIMIT 5",$now));
    foreach($ids as $id)aksp_process((int)$id);
    // Remover somente arquivos próprios sem tarefas ainda pendentes; manter logs.
    $dir=aksp_image_dir()['path'];$files=glob($dir.'/*.jpg')?:[];
    foreach(array_slice($files,0,200) as $file){if(filemtime($file)>time()-2*DAY_IN_SECONDS)continue;$name=basename($file);
        if(!$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE image_name=%s AND status IN ('queued','running','failed','uncertain') AND created_at>%s",$name,gmdate('Y-m-d H:i:s',time()-9*DAY_IN_SECONDS))))aksp_remove_image($name);
    }
}
function aksp_process($id){
    global $wpdb;$t=aksp_table();$c=aksp_config();$scope=$c['enabled']?'':' AND manual=1';
    if(empty(aksp_connection()['token']))return;
    $now=aksp_now();$claimed=$wpdb->query($wpdb->prepare("UPDATE $t SET status='running',locked_at=%s,updated_at=%s WHERE id=%d AND status='queued' AND next_at<=%s$scope",$now,$now,$id,$now));if($claimed!==1)return;
    $j=aksp_get_job($id);if(!$j)return;$final=false;
    try{
        $conn=aksp_connection();$target=$j->platform==='instagram'?($conn['ig_id']??''):($conn['page_id']??'');$token=aksp_open($conn['token']??'');
        if($token===''||$target!==$j->target_id||$target!==($j->platform==='instagram'?$c['ig_id']:$c['page_id'])||aksp_app_secret()==='')throw new AKSP_Meta_Error('Conexão indisponível ou conta alterada.');
        if(get_post_status($j->post_id)!=='publish')throw new AKSP_Meta_Error('Artigo não está publicado.');
        if($j->stage==='publishing'){ $final=true;throw new AKSP_Meta_Error('Publicação anterior não confirmada.',false,true); }
        if($j->stage==='prepare'){
            $remote=$j->platform==='instagram'?aksp_graph('POST',$target.'/media',['image_url'=>$j->image_url,'media_type'=>'STORIES'],$token):aksp_graph('POST',$target.'/photos',['url'=>$j->image_url,'published'=>'false'],$token);
            $rid=(string)($remote['id']??'');if(!aksp_id($rid))throw new AKSP_Meta_Error('Meta não retornou ID da mídia.',true);
            aksp_must_update($id,['stage'=>'ready','remote_id'=>$rid]);$j->stage='ready';$j->remote_id=$rid;
        }
        if($j->platform==='instagram'){
            $state=aksp_graph('GET',$j->remote_id,['fields'=>'status_code'],$token)['status_code']??'';
            if($state==='IN_PROGRESS')throw new AKSP_Meta_Error('Container em processamento.',true);
            if($state!=='FINISHED')throw new AKSP_Meta_Error('Container não disponível para publicação ('.sanitize_key($state).').');
        }
        // Persistir a intenção ANTES do POST irreversível. A falha ambígua exige reconciliação manual.
        aksp_must_update($id,['stage'=>'publishing']);$final=true;
        $out=$j->platform==='instagram'?aksp_graph('POST',$target.'/media_publish',['creation_id'=>$j->remote_id],$token):aksp_graph('POST',$target.'/photo_stories',['photo_id'=>$j->remote_id],$token);
        $published=(string)($out['id']??$out['post_id']??$out['story_id']??'');
        if($published===''&&empty($out['success']))throw new AKSP_Meta_Error('Meta não confirmou publicação.',false,true);
        aksp_must_update($id,['status'=>'published','stage'=>'done','published_id'=>$published,'error'=>'','locked_at'=>null]);
    }catch(Throwable $e){
        $meta=$e instanceof AKSP_Meta_Error;$attempts=(int)$j->attempts+1;$ambiguous=$final&&(!$meta||$e->ambiguous);
        $retry=!$ambiguous&&$meta&&$e->transient&&$attempts<8;
        $status=$ambiguous?'uncertain':($retry?'queued':'failed');$next=time()+min(900,30*(2**min($attempts,5)));
        $update=['status'=>$status,'attempts'=>$attempts,'next_at'=>gmdate('Y-m-d H:i:s',$next),'locked_at'=>null,'error'=>$meta?substr($e->getMessage(),0,250):'Falha interna; consulte o administrador.'];
        if($final&&!$ambiguous)$update['stage']='ready';
        aksp_update($id,$update);if($retry)aksp_schedule($id,$next);
    }
}
function aksp_retry_admin(){
    if(!current_user_can('manage_options'))wp_die('Acesso negado.',403);check_admin_referer('aksp_retry');
    $id=absint($_POST['id']??0);$j=aksp_get_job($id);
    if(!$j||$j->status!=='failed'||$j->stage==='publishing')aksp_notice('Somente falhas definitivas podem ser reenfileiradas. Estados incertos exigem verificação manual.');
    global $wpdb;$t=aksp_table();$now=aksp_now();$ok=$wpdb->query($wpdb->prepare("UPDATE $t SET status='queued',attempts=0,next_at=%s,updated_at=%s,error='' WHERE id=%d AND status='failed' AND stage<>'publishing'",$now,$now,$id));if($ok===1)aksp_schedule($id,time());aksp_notice('Solicitação de reprocessamento registrada.');
}
