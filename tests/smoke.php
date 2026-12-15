<?php
// Standalone smoke tests with deterministic WordPress/Graph/DB doubles. No network.
define('ABSPATH',__DIR__.'/');define('AKSP_META_APP_SECRET','test-secret');
function wp_salt($k){return 'test-salt-'.$k;}
function wp_parse_args($a,$b){return array_merge($b,$a);}
function get_option($k,$d=[]){global $options;return $options[$k]??$d;}
function wp_parse_url($u,$component=-1){return parse_url($u,$component);}
function home_url(){return 'https://akillibrasil.com/news';}
function get_post_status($id){return 'publish';}
function sanitize_key($s){return preg_replace('/[^a-z0-9_\-]/','',strtolower($s));}
function add_query_arg($p,$u){return $u.'?'.http_build_query($p);}
function is_wp_error($v){return $v instanceof Exception;}
function wp_remote_retrieve_response_code($r){return $r['http'];}
function wp_remote_retrieve_body($r){return json_encode($r['data']);}
function wp_remote_request($url,$args){global $responses,$calls;$calls[]=[$url,$args];if(!$responses)throw new RuntimeException('Unexpected HTTP request');return array_shift($responses);}
function function_stub(){}
require __DIR__.'/../includes/core.php';require __DIR__.'/../includes/meta.php';require __DIR__.'/../includes/queue.php';
class DBMock{
 public $prefix='wp_';public $row;
 function prepare($sql,...$args){return $sql;}
 function query($sql){if(str_contains($sql,"SET status='running'")){if($this->row->status!=='queued'||(str_contains($sql,'AND manual=1')&&empty($this->row->manual)))return 0;$this->row->status='running';return 1;}throw new RuntimeException('Unexpected DB query');}
 function get_row($sql){return clone $this->row;}
 function update($table,$data,$where){foreach($data as $k=>$v)$this->row->$k=$v;return 1;}
}
$n=0;function check($v,$label){global $n;if(!$v)throw new RuntimeException('FAIL: '.$label);$n++;echo "PASS $label\n";}
$options=['aksp_config'=>['enabled'=>1,'hosts'=>'cdn.example.com'],'aksp_connection'=>['ig_id'=>'17841406776595764','page_id'=>'897754133579178','token'=>aksp_seal('test-token')]];
check(aksp_open(aksp_seal('abc'))==='abc','Sodium roundtrip');
$raw=base64_decode(aksp_seal('abc'));$raw[30]=chr(ord($raw[30])^1);check(aksp_open(base64_encode($raw))==='','Reject modified ciphertext');
check(aksp_id('1506539578092805')&&!aksp_id('1/2'),'Validate Meta ID');
check(aksp_valid_version('v27.0')&&!aksp_valid_version('v27.0/evil'),'Validate Graph version');
check(aksp_host_allowed('https://akillibrasil.com/img.jpg'),'Allow same origin host');
check(aksp_host_allowed('https://cdn.example.com/img.jpg'),'Allow configured CDN');
check(!aksp_host_allowed('https://akillibrasil.com.evil.example/x'),'Reject lookalike host');
check(!aksp_host_allowed('http://akillibrasil.com/x'),'Reject HTTP');
check(!aksp_host_allowed('https://user@akillibrasil.com/x'),'Reject URL credentials');
check(!aksp_host_allowed('https://127.0.0.1/x'),'Reject loopback');
check(!aksp_host_allowed('https://akillibrasil.com:8443/x'),'Reject alternate port');
check(aksp_valid_image(file_get_contents(__DIR__.'/story.jpg')),'Accept JPEG 1080x1920');
check(!aksp_valid_image(file_get_contents(__DIR__.'/square.jpg')),'Reject square JPEG');
check(!aksp_valid_image('not an image'),'Reject invalid bytes');
check(!aksp_valid_image(str_repeat('x',8*1024*1024+1)),'Reject oversized file');
function job($p){return (object)['id'=>1,'post_id'=>123,'platform'=>$p,'target_id'=>$p==='instagram'?'17841406776595764':'897754133579178','image_url'=>'https://akillibrasil.com/img.jpg','status'=>'queued','stage'=>'prepare','remote_id'=>'','attempts'=>0,'manual'=>0];}
function ok($d){return ['http'=>200,'data'=>$d];}
$wpdb=new DBMock();$wpdb->row=job('instagram');$responses=[ok(['id'=>'123']),ok(['status_code'=>'FINISHED']),ok(['id'=>'456'])];$calls=[];aksp_process(1);
check($wpdb->row->status==='published'&&$wpdb->row->published_id==='456','Instagram happy path (mock)');
check($calls[0][1]['body']['media_type']==='STORIES'&&str_ends_with($calls[2][0],'/media_publish'),'Instagram Stories endpoint sequence');
check($calls[0][1]['headers']['Authorization']==='Bearer test-token'&&isset($calls[0][1]['body']['appsecret_proof']),'Graph authorization and proof');
$prior=count($calls);aksp_process(1);check(count($calls)===$prior,'Published job cannot be claimed again');
$wpdb->row=job('facebook');$responses=[ok(['id'=>'123']),ok(['success'=>true,'post_id'=>'456_789'])];$calls=[];aksp_process(1);
check($wpdb->row->status==='published','Facebook happy path (mock)');
check($calls[0][1]['body']['published']==='false'&&str_ends_with($calls[1][0],'/photo_stories'),'Facebook unpublished photo then story');
$wpdb->row=job('instagram');$responses=[ok(['id'=>'123']),ok(['status_code'=>'IN_PROGRESS'])];$calls=[];aksp_process(1);
check($wpdb->row->status==='queued'&&$wpdb->row->stage==='ready'&&count($calls)===2,'Wait for container without publishing');
$wpdb->row=job('facebook');$responses=[ok(['id'=>'123']),new RuntimeException('transport timeout')];$calls=[];aksp_process(1);
check($wpdb->row->status==='uncertain'&&$wpdb->row->stage==='publishing','Ambiguous final result stops retry');
$wpdb->row=job('facebook');$responses=[ok(['id'=>'123']),['http'=>400,'data'=>['error'=>['code'=>190,'message'=>'DO NOT LOG TOKEN']]]];$calls=[];aksp_process(1);
check($wpdb->row->status==='failed'&&!str_contains($wpdb->row->error,'DO NOT LOG TOKEN'),'Token error fails without exposing raw message');
$wpdb->row=job('facebook');$responses=[['http'=>429,'data'=>['error'=>['code'=>4]]]];$calls=[];aksp_process(1);
check($wpdb->row->status==='queued'&&$wpdb->row->attempts===1,'Rate limit triggers retry');

// v0.1.1: only an explicitly authorized server-side manual submission can bypass the REST switch.
$options['aksp_config']['enabled']=0;
$wpdb->row=job('facebook');$calls=[];$responses=[];aksp_process(1);
check($wpdb->row->status==='queued'&&count($calls)===0,'REST job stays paused when automation is off');
$wpdb->row=job('facebook');$wpdb->row->manual=1;$responses=[ok(['id'=>'123']),ok(['success'=>true,'post_id'=>'456_789'])];$calls=[];aksp_process(1);
check($wpdb->row->status==='published'&&count($calls)===2,'Manual Facebook job runs when automation is off');
$wpdb->row=job('instagram');$wpdb->row->manual=1;$responses=[ok(['id'=>'123']),ok(['status_code'=>'FINISHED']),ok(['id'=>'456'])];$calls=[];aksp_process(1);
check($wpdb->row->status==='published'&&count($calls)===3,'Manual Instagram job runs when automation is off');
$wpdb->row=job('facebook');$wpdb->row->manual=1;$old=$options['aksp_connection'];$options['aksp_connection']=[];$responses=[];$calls=[];aksp_process(1);
check($wpdb->row->status==='queued'&&count($calls)===0,'Manual job pauses when disconnected');$options['aksp_connection']=$old;
class WP_Error extends Exception{function __construct($code,$message,$data=[]){parent::__construct($message);}function get_error_message(){return $this->getMessage();}}
class WP_REST_Request{private array $p=[];function __construct($method='POST'){}function set_param($k,$v){$this->p[$k]=$v;}function get_param($k){return $this->p[$k]??null;}}
class WP_REST_Response{function __construct(private $data,private $status){}function get_data(){return $this->data;}function get_status(){return $this->status;}}
function absint($v){return abs((int)$v);}
function get_post_type($id){return $id===123?'post':'page';}
function current_user_can($c,...$args){global $admin;return $c!=='manage_options'||$admin;}
function trailingslashit($s){return rtrim($s,'/').'/';}
function wp_upload_dir(){global $temp;return ['basedir'=>$temp,'baseurl'=>'https://akillibrasil.com/uploads'];}
function wp_mkdir_p($d){return is_dir($d)||mkdir($d,0700,true);}
class EnqueueDB {
 public $prefix='wp_';public array $rows=[];
 function prepare($sql,...$args){return [$sql,$args];}
 function get_row($q){[$sql,$a]=$q;return $this->rows[implode('|',$a)]??null;}
 function query($q){[$sql,$a]=$q;if(!str_starts_with($sql,'INSERT INTO'))throw new RuntimeException('Unexpected query');[$post,$platform,$manual,$target,$url,$name,$next,$created,$updated]=$a;$k=implode('|',[$post,$platform,$target]);if(isset($this->rows[$k]))return 0;$this->rows[$k]=(object)['id'=>count($this->rows)+1,'post_id'=>$post,'platform'=>$platform,'manual'=>$manual,'target_id'=>$target,'image_url'=>$url,'image_name'=>$name,'status'=>'queued','stage'=>'prepare','attempts'=>0,'published_id'=>'','next_at'=>$next,'updated_at'=>$updated,'error'=>''];return 1;}
}
$wpdb=new EnqueueDB();$temp=sys_get_temp_dir().'/aksp-tests-'.bin2hex(random_bytes(8));$admin=true;
$r=new WP_REST_Request();$r->set_param('post_id',123);$r->set_param('platforms',['instagram','facebook']);$r->set_param('publish_now',true);$r->set_param('manual',true);
check(is_wp_error(aksp_enqueue($r))&&count($wpdb->rows)===0,'REST cannot enable manual mode by payload');
$admin=false;check(is_wp_error(aksp_enqueue_internal($r,true,file_get_contents(__DIR__.'/story.jpg')))&&count($wpdb->rows)===0,'Manual enqueue requires administrator');$admin=true;
check(is_wp_error(aksp_enqueue_internal($r,true,file_get_contents(__DIR__.'/square.jpg')))&&count($wpdb->rows)===0,'Manual upload rejects wrong dimensions');
$r->set_param('platforms',['bad']);check(is_wp_error(aksp_enqueue_internal($r,true,file_get_contents(__DIR__.'/story.jpg')))&&count($wpdb->rows)===0,'Manual upload rejects invalid destination');
$r->set_param('platforms',['instagram','facebook']);$bytes=file_get_contents(__DIR__.'/story.jpg');$out=aksp_enqueue_internal($r,true,$bytes);$data=$out->get_data();
check($out->get_status()===202&&count($data['jobs'])===2&&$data['jobs'][0]['source']==='manual'&&$data['jobs'][1]['source']==='manual','Manual upload enqueues both destinations with manual flag');
check(count(glob($temp.'/akilli-stories/*.jpg'))===1,'Manual upload saves a single shared JPEG, not an attachment');
$out=aksp_enqueue_internal($r,true,$bytes);check($out->get_status()===200&&!empty($out->get_data()['duplicate'])&&count($wpdb->rows)===2&&count(glob($temp.'/akilli-stories/*.jpg'))===1,'Repeated manual submission preserves idempotency');
// An existing automatic job cannot be promoted to manual by re-submitting the same article.
foreach($wpdb->rows as $row)$row->manual=0;
$out=aksp_enqueue_internal($r,true,$bytes);check($out->get_status()===200&&$out->get_data()['jobs'][0]['source']==='rest','Manual submission does not promote an existing REST job');
foreach(glob($temp.'/akilli-stories/*.jpg') as $f)unlink($f);rmdir($temp.'/akilli-stories');rmdir($temp);
echo "$n tests passed\n";
