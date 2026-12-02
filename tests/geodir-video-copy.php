<?php
// Render the actual bridge without loading WordPress or querying a provider.
define('ABSPATH',__DIR__);
$GLOBALS['sharing']=false;
class Koopo_Video_Geodir {static function enabled(){return $GLOBALS['sharing'];}}
class Koopo_Video_Settings {static function allowed_video_mimes(){return ['video/mp4'];}static function max_upload_mb(){return 100;}}
function add_action(...$a){}function add_filter(...$a){}function apply_filters($h,$v){return $v;}function __($s,...$a){return $s;}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}function esc_attr($s){return esc_html($s);}function esc_url_raw($s){return $s;}function esc_html_e($s,...$a){echo esc_html($s);}
function get_the_ID(){return 0;}function wp_enqueue_style(...$a){}function wp_enqueue_script(...$a){}function wp_create_nonce($a){return 'nonce';}function rest_url($p){return 'http://localhost/wp-json/'.$p;}function wp_json_encode($v){return json_encode($v);}function sanitize_key($s){return $s;}
function wp_nonce_field(...$a){echo '<input type="hidden" name="nonce">';}
require __DIR__.'/../includes/geodir-bunny-video/class-koopo-geodir-bunny-video.php';
function check($v,$m){if(!$v)throw new RuntimeException($m);echo "PASS $m\n";}
$bridge=Koopo_Geodir_Bunny_Video::instance();
function render_upload($bridge,$fallback,$type){$property=new ReflectionProperty($bridge,'rendered');if(PHP_VERSION_ID<80100)$property->setAccessible(true);$property->setValue(null,false);ob_start();if($fallback)$bridge->render_fallback_after_video_field($type);else echo $bridge->render_form_field('', ['post_type'=>$type,'desc'=>'Upload videos to Bunny Stream for this listing.']);return ob_get_clean();}
foreach(['gd_place','gd_event'] as $type){
 $fields=[['name'=>'video','frontend_title'=>'Video','desc'=>'Add video code here','is_required'=>false,'packages'=>'10,20'],['name'=>'koopo_bunny_videos','desc'=>'Old upload text'],['name'=>'other','desc'=>'Keep this']];
 $filtered=$bridge->listing_field_copy($fields,0,$type);
 check($filtered[0]['frontend_title']==='Video Links'&&str_contains($filtered[0]['desc'],'https://www.youtube.com/watch?v=M7lc1UVf-VE')&&str_contains($filtered[0]['desc'],'one URL per line'),"$type browser URL example and multiline guidance");
 check($filtered[0]['packages']==='10,20'&&$filtered[0]['is_required']===false&&$filtered[2]===$fields[2],"$type unrelated field rules preserved");
 foreach([false,true] as $fallback){$html=render_upload($bridge,$fallback,$type);check(!str_contains($html,'Bunny Stream')&&str_contains($html,'Upload Video')&&str_contains($html,'help more people discover you'),"$type upload rendering hides provider and encourages upload");check(!str_contains($html,'Koopo feed')&&!str_contains($html,'video search'),"$type disabled sharing does not promise public discovery");}
}
$fields=[['name'=>'video','desc'=>'Keep']];check($bridge->listing_field_copy($fields,0,'post')===$fields,'unsupported forms unchanged');
$GLOBALS['sharing']=true;check(str_contains(Koopo_Geodir_Bunny_Video::upload_help(),'Koopo feed and video search'),'enabled sharing describes feed and search');check(str_contains(Koopo_Geodir_Bunny_Video::video_link_help(),'directly below'),'enabled URL guidance distinguishes feed uploads');
