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
 function query($sql){if(str_contains($sql,"SET status='running'")){if($this->row->status!=='queued')return 0;$this->row->status='running';return 1;}throw new RuntimeException('Unexpected DB query');}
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
function job($p){return (object)['id'=>1,'post_id'=>123,'platform'=>$p,'target_id'=>$p==='instagram'?'17841406776595764':'897754133579178','image_url'=>'https://akillibrasil.com/img.jpg','status'=>'queued','stage'=>'prepare','remote_id'=>'','attempts'=>0];}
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
echo "$n tests passed\n";
