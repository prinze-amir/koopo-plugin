<?php
// Standalone integration harness: no WordPress bootstrap, DB or provider requests.
define('ABSPATH', __DIR__); define('DAY_IN_SECONDS',86400);
class WP_Error { public function __construct(public $code, public $message='', public $data=[]) {} }
class WP_REST_Request { public function __construct(public $params){} public function get_param($key){return $this->params[$key]??null;} }
class WP_REST_Response { public function __construct(public $data,public $status){} }
class Koopo_Video {
 const CPT='koopo_video', META_PUBLICATION_MODE='publication', META_VISIBILITY='visibility', META_SOURCE_TYPE='source', META_TYPE='type', META_STATUS='status', META_PROVIDER='provider', META_PROVIDER_ID='guid', META_UPLOAD_SIZE='size', META_UPLOAD_MIME='mime', META_UPLOAD_STARTED_AT='started', META_RIGHTS_CONFIRMATION='rights', RIGHTS_POLICY_VERSION='1';
}
class GeoDir_Post_Data { static function can_edit($id,$user){return ($GLOBALS['posts'][$id]['post_author']??0)===$user;} }
class GeoDir_Post_Limit { static function user_can_add_post($args,$error){return $GLOBALS['limit']??true;} }
class Koopo_Video_Settings { static function validate_upload_constraints($mime,$size){return $mime==='video/mp4'&&$size>0?true:new WP_Error('invalid');} }
class Koopo_Video_REST { static function provider_for($p){return new Koopo_Video_Provider_Bunny;} static function enforce_rate_limit(...$a){return true;} }
class Koopo_Video_Provider_Bunny {
 function init_upload($a){return ['provider_video_id'=>'guid-'.count($GLOBALS['posts']),'upload'=>['url'=>'mock']];}
 function complete_upload($a){$GLOBALS['completed_guid']=$a['provider_video_id'];return ['status'=>'ready'];}
 function fetch_video_state($id){return ['ready'=>true,'urls'=>[]];}
 function embed_url(...$a){return 'https://example.test/player';}
}
function add_action(...$a){} function add_filter(...$a){} function apply_filters($h,$v){return $v;}
function get_current_user_id(){return $GLOBALS['user'];} function is_user_logged_in(){return !!get_current_user_id();}
function current_user_can(...$a){return false;} function is_wp_error($v){return $v instanceof WP_Error;}
function absint($v){return abs((int)$v);} function sanitize_key($s){return (string)$s;} function sanitize_text_field($s){return (string)$s;} function sanitize_file_name($s){return $s;}
function wp_insert_post($p,$error){$id=count($GLOBALS['posts'])+100;$GLOBALS['posts'][$id]=$p;return $id;}
function update_post_meta($id,$k,$v){$GLOBALS['meta'][$id][$k]=$v;} function get_post_meta($id,$k,$single){return $GLOBALS['meta'][$id][$k]??'';} function delete_post_meta($id,$k){unset($GLOBALS['meta'][$id][$k]);}
function get_post_type($id){return $GLOBALS['posts'][$id]['post_type']??false;} function get_the_title($id){return $GLOBALS['posts'][$id]['post_title']??'';}
function wp_generate_password(...$a){return bin2hex(random_bytes(24));} function current_time(...$a){return gmdate('Y-m-d H:i:s');}
function rest_sanitize_boolean($v){return $v===true;} function esc_url_raw($s){return $s;} function __($s,...$a){return $s;}
function wp_unslash($s){return $s;} function wp_verify_nonce($n,$a){return $n==='valid';}
function check($v,$m){if(!$v)throw new RuntimeException($m);echo "PASS $m\n";}
require __DIR__.'/../includes/geodir-bunny-video/class-koopo-geodir-bunny-video.php';
$GLOBALS['posts']=[]; $GLOBALS['meta']=[]; $GLOBALS['user']=7;
$bridge=Koopo_Geodir_Bunny_Video::instance();
foreach(['gd_place','gd_event'] as $type){
 $req=new WP_REST_Request(['post_id'=>0,'post_type'=>$type,'name'=>'test.mp4','mime'=>'video/mp4','size'=>123,'rights_confirmation'=>true]);
 check($bridge->can_upload_from_request($req)===true,"$type creation authorized");
 $init=$bridge->rest_init_upload($req)->data; $id=$init['video_id'];
 check(get_post_meta($id,'publication',true)==='draft' && get_post_meta($id,'visibility',true)==='private',"$type remains private draft");
 $params=['post_id'=>0,'post_type'=>$type,'video_id'=>$id,'session_token'=>$init['session_token'],'provider_video_id'=>'attacker-guid'];
 $GLOBALS['user']=8;check(is_wp_error($bridge->rest_complete_upload(new WP_REST_Request($params))),"$type foreign owner denied");$GLOBALS['user']=7;
 $bad=$params;$bad['session_token']='wrong';check(is_wp_error($bridge->rest_complete_upload(new WP_REST_Request($bad))),"$type bad token denied");
 $session=get_post_meta($id,Koopo_Geodir_Bunny_Video::SESSION_META,true);$expired=$session;$expired['expires']=time()-1;
 update_post_meta($id,Koopo_Geodir_Bunny_Video::SESSION_META,$expired);
 check(is_wp_error($bridge->rest_complete_upload(new WP_REST_Request($params))),"$type expired session denied");
 update_post_meta($id,Koopo_Geodir_Bunny_Video::SESSION_META,$session);
 $wrong=$id+2000;$GLOBALS['posts'][$wrong]=['post_type'=>$type==='gd_place'?'gd_event':'gd_place','post_author'=>7];
 $cross=$params;$cross['post_id']=$wrong;
 check(is_wp_error($bridge->rest_complete_upload(new WP_REST_Request($cross))),"$type cross-type binding denied");
 $item=$bridge->rest_complete_upload(new WP_REST_Request($params))->data;
 check($GLOBALS['completed_guid']===$init['provider_video_id'],"$type ignores client GUID");
 $listing=$id+1000;$GLOBALS['posts'][$listing]=['post_type'=>$type,'post_author'=>7];
 $_POST=['koopo_geodir_bunny_video_nonce'=>'valid','koopo_bunny_videos_payload'=>json_encode([$item])];
 $post=(object)['ID'=>$listing,'post_type'=>$type];$bridge->save_listing_videos([],null,$post);
 check(get_post_meta($id,'_koopo_video_source_post_id',true)===$listing,"$type binds canonical record");
 $saved=get_post_meta($listing,Koopo_Geodir_Bunny_Video::META_KEY,true);
 check(count($saved)===1 && $saved[0]['video_id']===$id && !isset($saved[0]['session_token']),"$type persists canonical ID without token");
 $_POST['koopo_bunny_videos_payload']=json_encode($saved);$bridge->save_listing_videos([],null,$post,true);
 check(count(get_post_meta($listing,Koopo_Geodir_Bunny_Video::META_KEY,true))===1,"$type repeated save is idempotent");
 $_POST['koopo_bunny_videos_payload']=json_encode([['provider_video_id'=>'foreign']]);$bridge->save_listing_videos([],null,$post,true);
 check(get_post_meta($listing,Koopo_Geodir_Bunny_Video::META_KEY,true)===$saved,"$type forged payload cannot replace saved media");
 $bridge->rest_remove_video(new WP_REST_Request(['post_id'=>$listing,'provider_video_id'=>$init['provider_video_id']]));
 check(!get_post_meta($id,'_koopo_video_source_post_id',true),"$type removal detaches source");
 check(is_wp_error($bridge->rest_complete_upload(new WP_REST_Request($params))),"$type removed session cannot reattach");
}
$GLOBALS['limit']=new WP_Error('limit');check(is_wp_error($bridge->can_upload_from_request(new WP_REST_Request(['post_type'=>'gd_place']))),'creation limit enforced');
check(is_wp_error($bridge->rest_init_upload(new WP_REST_Request(['mime'=>'video/mp4','size'=>5]))),'rights confirmation required');
