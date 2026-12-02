<?php
if(!defined('WP_CLI')||!WP_CLI||!defined('WP_HTTP_BLOCK_EXTERNAL')||!WP_HTTP_BLOCK_EXTERNAL||get_option('home')!=='http://localhost:8085'||Koopo_Video_Geodir::enabled())throw new RuntimeException('Guarded local/off execution required');
global $wpdb;$checks=[];$sources=[];$videos=[];$failure=null;$counter=0;
$assert=static function($condition,$label)use(&$checks){if(!$condition)throw new RuntimeException($label);$checks[]=$label;};
$call=static function($method,$path,$body=[]){$r=new WP_REST_Request($method,$path);if($method==='GET')$r->set_query_params($body);else$r->set_body_params($body);return rest_do_request($r);};
$mock=static function($pre,$args,$url)use(&$counter){if(parse_url($url,PHP_URL_HOST)!=='video.bunnycdn.com')return $pre;$method=$args['method']??'GET';if($method==='POST'){$counter++;$data=['guid'=>sprintf('00000000-0000-4000-8000-%012d',800+$counter)];}elseif($method==='GET')$data=['guid'=>basename(parse_url($url,PHP_URL_PATH)),'status'=>4,'hasMP4Fallback'=>true,'availableResolutions'=>'240p,360p','width'=>360,'height'=>640,'length'=>5,'framerate'=>24];else return new WP_Error('blocked','No remote mutations allowed');return ['headers'=>[],'body'=>wp_json_encode($data),'response'=>['code'=>200],'cookies'=>[]];};
add_filter('pre_http_request',$mock,PHP_INT_MAX,3);wp_set_current_user(2);
$init=static function($type,$post=0)use($call,&$videos){$r=$call('POST','/koopo/v1/geodir/bunny-videos/init',['post_type'=>$type,'post_id'=>$post,'name'=>'Native contract fixture','mime'=>'video/mp4','size'=>1234,'rights_confirmation'=>true]);if($r->get_status()!==200)throw new RuntimeException('init failed '.$r->get_status());$d=$r->get_data();$videos[]=$d['video_id'];if(($d['binding_contract']??'')!=='listing-session-v1')throw new RuntimeException('Native binding capability marker missing');return$d;};
try{
 $assert(!Koopo_Video_Geodir::enabled(),'publication starts OFF');
 foreach(['gd_place'=>'places','gd_event'=>'events'] as $type=>$base){
  $session=$init($type);$ref=['video_id'=>$session['video_id'],'session_token'=>$session['session_token']];
  $complete=$call('POST','/koopo/v1/geodir/bunny-videos/complete',['post_type'=>$type,'post_id'=>0]+$ref);$assert($complete->get_status()===200,"$type completes private unbound session");
  $count=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s",$type));
  $payload=['title'=>'Native session contract '.$type,'content'=>'Local isolated fixture','status'=>'draft','latitude'=>'40.7','longitude'=>'-74.0','post_category'=>array_map('intval',get_terms(['taxonomy'=>$type.'category','hide_empty'=>false,'fields'=>'ids','number'=>1])),'uploaded_videos'=>[['video_id'=>$ref['video_id'],'session_token'=>str_repeat('x',48)]]];
  $bad=$call('POST','/geodir/v2/'.$base,$payload);$d=$bad->get_data();if(isset($d["id"]))$sources[]=(int)$d["id"]; $assert($bad->get_status()===403,"$type rejects forged token before creation: ".$bad->get_status()." ".wp_json_encode($d));
  $assert($count===(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=%s",$type)),"$type forged session creates no listing");
  $payload['uploaded_videos']=[$ref];$created=$call('POST','/geodir/v2/'.$base,$payload);
  if(!in_array($created->get_status(),[200,201],true))throw new RuntimeException('GeoDirectory create failed '.$type.' '.wp_json_encode($created->get_data()));
  $data=$created->get_data();$source=(int)$data['id'];$sources[]=$source;
  $assert((int)get_post_meta($ref['video_id'],Koopo_Video_Geodir::SOURCE,true)===$source,"$type REST save binds canonical source");
  $items=get_post_meta($source,Koopo_Video_Geodir::LISTING,true);$assert(count($items)===1&&(int)$items[0]['video_id']===$ref['video_id'],"$type listing stores canonical video");
  $assert(strpos(wp_json_encode($data),$ref['session_token'])===false,"$type response does not expose upload token");
  $assert(get_post_status($ref['video_id'])==='draft'&&get_post_meta($ref['video_id'],Koopo_Video::META_VISIBILITY,true)==='private',"$type canonical stays private draft");
  $preserve=$items;$preserve[0]['qa_preserve_marker']='untouched';update_post_meta($source,Koopo_Video_Geodir::LISTING,$preserve);
  $empty=$call('POST','/geodir/v2/'.$base.'/'.$source,['uploaded_videos'=>[]]);$assert($empty->get_status()===200&&get_post_meta($source,Koopo_Video_Geodir::LISTING,true)===$preserve,"$type empty session array preserves existing media byte-for-byte");
  update_post_meta($source,Koopo_Video_Geodir::LISTING,$items);
  $repeat=$call('POST','/geodir/v2/'.$base.'/'.$source,['uploaded_videos'=>[$ref]]);$assert($repeat->get_status()===200&&count(get_post_meta($source,Koopo_Video_Geodir::LISTING,true))===1,"$type repeated update is idempotent");
  $r=$call('GET','/koopo/v1/geodir/bunny-videos/listing',['post_id'=>$source,'post_type'=>$type]);$assert($r->get_status()===200&&count($r->get_data())===1,"$type owner can load videos for edit");
  wp_set_current_user(201);$r=$call('GET','/koopo/v1/geodir/bunny-videos/listing',['post_id'=>$source,'post_type'=>$type]);$assert($r->get_status()===403,"$type unrelated user cannot load editor videos");wp_set_current_user(2);
  $other=$type==='gd_place'?'events':'places';$bad=$call('POST','/geodir/v2/'.$other,['title'=>'Must not be created','status'=>'draft','post_category'=>array_map('intval',get_terms(['taxonomy'=>($type==='gd_place'?'gd_event':'gd_place').'category','hide_empty'=>false,'fields'=>'ids','number'=>1])),'uploaded_videos'=>[$ref]]);$assert($bad->get_status()===403,"$type cross-type session denied");
  $pending=$init($type,$source);$r=$call('POST','/koopo/v1/geodir/bunny-videos/remove',['post_id'=>$source,'post_type'=>$type,'video_id'=>$pending['video_id'],'session_token'=>$pending['session_token'],'provider_video_id'=>$pending['provider_video_id']]);$assert($r->get_status()===200,"$type failed/pending edit upload can be cancelled");
  $r=$call('POST','/koopo/v1/geodir/bunny-videos/complete',['post_id'=>$source,'post_type'=>$type,'video_id'=>$pending['video_id'],'session_token'=>$pending['session_token']]);$assert($r->get_status()===403,"$type cancelled session cannot complete later");
  $r=$call('POST','/koopo/v1/geodir/bunny-videos/remove',['post_id'=>$source,'post_type'=>$type,'provider_video_id'=>$session['provider_video_id']]);$assert($r->get_status()===200&&!get_post_meta($ref['video_id'],Koopo_Video_Geodir::SOURCE,true),"$type removing attached video detaches canonical");
 }
 $assert(!Koopo_Video_Geodir::enabled(),'publication ends OFF');
}catch(Throwable $e){$failure=$e->getMessage();}
finally{wp_set_current_user(2);foreach($videos as $id){$guid=get_post_meta($id,Koopo_Video::META_PROVIDER_ID,true);if($guid)delete_option('koopo_bunny_mp4_'.md5(get_option('koopo_video_bunny_library_id').'|'.get_option('koopo_video_bunny_hostname').'|'.$guid));wp_delete_post($id,true);}foreach($sources as $id)wp_delete_post($id,true);remove_filter('pre_http_request',$mock,PHP_INT_MAX);echo 'NATIVE_CONTRACT='.wp_json_encode(['checks'=>count($checks),'labels'=>$checks,'failure'=>$failure,'source_ids'=>$sources,'publication_enabled'=>Koopo_Video_Geodir::enabled()])."\n";}
