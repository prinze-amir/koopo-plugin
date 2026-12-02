<?php
// Run only against the local WordPress database: php tests/... with wp-load preloaded.
if (!defined('ABSPATH') || !in_array(parse_url(home_url(),PHP_URL_HOST),array('localhost','127.0.0.1'),true)) { throw new RuntimeException('Local WordPress only.'); }
$c='Koopo_Influencer_Square_Revenue'; global $wpdb; $prefix=$wpdb->prefix.'koopo_is_revenue_';
$c::install(); $author=922000001; $other=922000002; $ids=array(); $batches=array(); $assertions=0;
$share=get_option('koopo_is_creator_share_percent',null); $sharing=get_option('koopo_is_revenue_sharing_enabled',null); $minimum=get_option($c::MINIMUM,null);
function verify_is($condition,$message) { global $assertions; $assertions++; if (!$condition) { throw new RuntimeException($message); } }
function rejects_is($fn,$message) { $rejected=false; try{$fn();}catch(Throwable $e){$rejected=true;} verify_is($rejected,$message); }
try {
    if ($wpdb->get_var("SELECT COUNT(*) FROM {$prefix}batches WHERE month IN ('2001-01','2001-02','2001-03')") || $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_author IN (922000001,922000002)")) { throw new RuntimeException('Fixture collision; no fixtures overwritten.'); }
    update_option('koopo_is_creator_share_percent',50);update_option('koopo_is_revenue_sharing_enabled',1);update_option($c::MINIMUM,20);
    foreach(array($author,$author,$other) as $owner) {
        $wpdb->insert($wpdb->posts,array('post_author'=>$owner,'post_date'=>'2001-01-01 00:00:00','post_date_gmt'=>'2001-01-01 00:00:00','post_title'=>'Revenue integration fixture','post_content'=>'','post_excerpt'=>'','post_status'=>'publish','post_type'=>'post','post_name'=>'is-revenue-'.wp_generate_uuid4(),'to_ping'=>'','pinged'=>'','post_content_filtered'=>''));
        $ids[]=(int)$wpdb->insert_id;
    }
    verify_is($c::micros('1.000001')===1000001,'exact money parsing');
    rejects_is(function()use($c){$c::micros('-1');},'negative rejected');
    rejects_is(function()use($c){$c::month('2001-13');},'invalid month rejected');
    $alloc=$c::allocate(1000001,array(1=>1,2=>2));verify_is(array_sum($alloc)===1000001,'allocation pool conserved');
    $batch=$c::import('koopo','2001-01',array(array('post_id'=>$ids[0],'revenue'=>'30')),'30','fixture-source'); $batches[]=$batch;
    verify_is($c::summary($author)['pending']===15,'pending share recorded');
    $again=$c::import('koopo','2001-01',array(array('post_id'=>$ids[0],'revenue'=>'30')),'30','fixture-source');verify_is($again===$batch && $c::summary($author)['pending']===15,'duplicate import replaced');
    rejects_is(function()use($c,$ids){$c::import('koopo','2001-01',array(array('post_id'=>$ids[0],'revenue'=>'31')),'30','invalid');},'over-pool import rolls back');
    verify_is($c::summary($author)['pending']===15,'rollback retained statement');
    rejects_is(function()use($c,$ids){$c::import('koopo','2001-01',array(array('post_id'=>$ids[0],'revenue'=>'1'),array('post_id'=>$ids[0],'revenue'=>'1')),'2','duplicate');},'duplicate post rejected');
    $c::close($batch,'fixture-reconciled');verify_is($c::summary($author)['approved_balance']===15 && !$c::summary($author)['payout_eligible'],'below threshold carries');
    rejects_is(function()use($c,$ids){$c::import('koopo','2001-01',array(array('post_id'=>$ids[0],'revenue'=>'99')),'99','overwrite');},'closed month immutable');
    $batch2=$c::import('koopo','2001-02',array(array('post_id'=>$ids[0],'revenue'=>'10')),'10','fixture-second');$batches[]=$batch2;
    $c::close($batch2,'fixture-close2');$s=$c::summary($author);verify_is($s['approved_balance']===20 && $s['payout_eligible'],'threshold combines prior months');
    verify_is($c::summary($other)['approved_balance']===0,'other author isolated');
    // Record only a synthetic payment in local fixture tables; no provider API is called.
    $c::record_payment($author,'20','fixture-is-payment');verify_is($c::summary($author)['approved_balance']===0,'paid balance deducted');
    $c::record_payment($author,'20','fixture-is-payment');verify_is($c::summary($author)['paid']===20,'payment retry idempotent');
    rejects_is(function()use($c,$author){$c::record_payment($author,'1','fixture-is-payment');},'conflicting duplicate rejected');
    rejects_is(function()use($c,$author){$c::record_payment($author,'20','fixture-is-payment2');},'second monthly payout blocked');
    $stats=$wpdb->prefix.'koopo_is_daily_stats';
    foreach(array($ids[0]=>1,$ids[1]=>3) as $id=>$weight) { $wpdb->insert($stats,array('post_id'=>$id,'stat_date'=>'2001-03-01','author_id'=>$author,'post_type'=>'post','post_status'=>'publish','qualified_views'=>$weight,'raw_views'=>$weight,'updated_at'=>'2001-03-01 00:00:00')); }
    $g=$c::import('google','2001-03',array(),'10','fixture-google-pool',true);$batches[]=$g;
    verify_is((int)$wpdb->get_var($wpdb->prepare("SELECT SUM(amount_micros) FROM {$prefix}lines WHERE batch_id=%d",$g))===10000000,'Google allocation reconciles');
    verify_is((int)$wpdb->get_var($wpdb->prepare("SELECT amount_micros FROM {$prefix}lines WHERE batch_id=%d AND post_id=%d",$g,$ids[1]))===7500000,'Google weights use correct month');
    verify_is((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}lines WHERE batch_id=%d AND attribution='allocated'",$g))===2,'allocation explicitly labeled');
    update_option('koopo_is_creator_share_percent',80);$c::import('google','2001-03',array(),'10','fixture-google-pool',true);
    verify_is((int)$wpdb->get_var($wpdb->prepare("SELECT share_bps FROM {$prefix}batches WHERE id=%d",$g))===5000,'pending share snapshot retained');
    echo json_encode(array('passed'=>$assertions,'scope'=>'local real MariaDB transactions; no wallet/provider calls'))."\n";
} finally {
    foreach($batches as $id){$wpdb->delete($prefix.'lines',array('batch_id'=>$id));$wpdb->delete($prefix.'batches',array('id'=>$id));}
    $wpdb->delete($prefix.'payments',array('payment_ref'=>'fixture-is-payment'));
    foreach($ids as $id){$wpdb->delete($wpdb->prefix.'koopo_is_daily_stats',array('post_id'=>$id));$wpdb->delete($wpdb->posts,array('ID'=>$id));clean_post_cache($id);}
    foreach(array('koopo_is_creator_share_percent'=>$share,'koopo_is_revenue_sharing_enabled'=>$sharing,$c::MINIMUM=>$minimum) as $key=>$value){if($value===null){delete_option($key);}else{update_option($key,$value);}}
}
