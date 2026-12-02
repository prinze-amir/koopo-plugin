<?php
if (!defined('ABSPATH')) { exit; }
/** Scheduled ad-profit distributions. This does not expose a member withdrawal endpoint. */
class Koopo_Creator_Distributions {
    public static function table(){global $wpdb;return $wpdb->prefix.'koopo_creator_distributions';}
    public static function boot(){
        add_action('init',[__CLASS__,'install'],4);
        add_action('init',function(){if(!wp_next_scheduled('koopo_creator_monthly_distributions'))wp_schedule_event(time()+300,'hourly','koopo_creator_monthly_distributions');},5);
        add_action('koopo_creator_monthly_distributions',[__CLASS__,'tick']);
        add_action('rest_api_init',function(){register_rest_route('koopo/v1','/internal/creator-distributions/tick',['methods'=>'POST','permission_callback'=>[__CLASS__,'scheduler_permission'],'callback'=>function(){self::tick();return rest_ensure_response(['ok'=>true,'execution_test'=>self::execution_enabled(false),'execution_live'=>self::execution_enabled(true)]);}]);});
    }
    public static function install(){
        if(get_option('koopo_creator_distributions_schema')==='1')return;
        global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$t=self::table();$c=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $t (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            author_id bigint unsigned NOT NULL,
            month char(7) NOT NULL,
            amount_minor bigint unsigned NOT NULL,
            currency char(3) NOT NULL DEFAULT 'USD',
            status varchar(32) NOT NULL DEFAULT 'scheduled',
            destination varchar(191) NOT NULL DEFAULT '',
            provider_ref varchar(191) NOT NULL DEFAULT '',
            mode varchar(8) NOT NULL DEFAULT '',
            note varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            attempted_at datetime NULL,
            completed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY author_month (author_id,month),
            UNIQUE KEY provider_ref_nonempty (id,provider_ref),
            KEY author_status (author_id,status)
        ) ENGINE=InnoDB $c;");
        if($wpdb->get_var("SHOW TABLES LIKE '$t'")===$t)update_option('koopo_creator_distributions_schema','1',false);
    }
    public static function scheduler_permission($request){
        $timestamp=(string)$request->get_header('X-Koopo-Timestamp');$signature=(string)$request->get_header('X-Koopo-Signature');$at=strtotime($timestamp);
        if(!$at||abs(time()-$at)>300)return new WP_Error('creator_scheduler_auth','Invalid scheduler authentication.',['status'=>401]);
        $settings=get_option('koopo_ads_bridge_settings',[]);$secret=defined('KOOPO_ADS_SYNC_SIGNING_SECRET')?(string)KOOPO_ADS_SYNC_SIGNING_SECRET:(string)($settings['service']['secret_key_reference']??'');
        $body=(string)$request->get_body();$data=json_decode($body,true);$path='/koopo/v1/internal/creator-distributions/tick';
        if(!$secret||($data['site']??'')!==wp_parse_url(home_url(),PHP_URL_HOST)||!hash_equals(hash_hmac('sha256',implode("\n",['POST',$path,$timestamp,$body]),$secret),$signature))return new WP_Error('creator_scheduler_auth','Invalid scheduler authentication.',['status'=>401]);
        return true;
    }
    private static function lock(){global $wpdb;if((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$wpdb->prefix.'koopo_is_revenue_lock'))!=='1')throw new RuntimeException('Revenue update busy.');$wpdb->query('START TRANSACTION');}
    private static function release($commit){global $wpdb;$wpdb->query($commit?'COMMIT':'ROLLBACK');$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$wpdb->prefix.'koopo_is_revenue_lock'));}
    private static function check($value){if($value===false)throw new RuntimeException('Distribution storage unavailable.');}
    public static function reserved($author){
        if(get_option('koopo_creator_distributions_schema')!=='1')return 0;
        global $wpdb;return (int)$wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(amount_minor),0) FROM '.self::table()." WHERE author_id=%d AND status NOT IN ('distributed','cancelled')",$author));
    }
    public static function render_admin(){
        if(!current_user_can('manage_options'))return;self::install();global $wpdb;
        $rows=$wpdb->get_results('SELECT author_id,month,amount_minor,status,note FROM '.self::table().' ORDER BY id DESC LIMIT 100',ARRAY_A);
        echo '<table class="widefat striped"><thead><tr><th>Creator</th><th>Distribution month</th><th>USD amount</th><th>Status</th></tr></thead><tbody>';
        foreach($rows as $r){$u=get_userdata($r['author_id']);echo '<tr><td>'.esc_html($u?$u->display_name:$r['author_id']).'</td><td>'.esc_html($r['month']).'</td><td>$'.esc_html(number_format_i18n($r['amount_minor']/100,2)).'</td><td>'.esc_html($r['status']).'<br>'.esc_html($r['note']).'</td></tr>';}
        if(!$rows)echo '<tr><td colspan="4">No distributions are scheduled yet.</td></tr>';echo '</tbody></table>';
    }
    public static function history($author){global $wpdb;self::install();return $wpdb->get_results($wpdb->prepare('SELECT public_id,month,amount_minor,currency,status,note,created_at,completed_at FROM '.self::table().' WHERE author_id=%d ORDER BY id DESC LIMIT 24',$author),ARRAY_A);}
    public static function reserve($author){
        self::install();global $wpdb;$ok=false;self::lock();
        try{
            $s=Koopo_Influencer_Square_Revenue::summary($author);
            if(!$s['payout_eligible']){$ok=true;return null;}
            $t=self::table();$month=gmdate('Y-m');$existing=$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE author_id=%d AND month=%s",$author,$month));
            if($existing){$ok=true;return (int)$existing;}
            $ready=class_exists('Koopo_Wallet_Creator_Income')?Koopo_Wallet_Creator_Income::connection($author):['ready'=>false];
            self::check($wpdb->insert($t,['public_id'=>wp_generate_uuid4(),'author_id'=>$author,'month'=>$month,'amount_minor'=>(int)round($s['available_for_distribution']*100),'status'=>!empty($ready['ready'])?'scheduled':'awaiting_connection','created_at'=>current_time('mysql',true)]));
            $id=(int)$wpdb->insert_id;$ok=true;return $id;
        }finally{self::release($ok);}
    }
    public static function tick(){
        self::install();global $wpdb;
        $authors=$wpdb->get_col('SELECT DISTINCT author_id FROM '.$wpdb->prefix.'koopo_is_revenue_lines ORDER BY author_id');
        foreach($authors as $id){try{self::reserve((int)$id);}catch(Throwable $e){error_log('Creator distribution queue: '.$e->getMessage());}}
        $rows=$wpdb->get_col('SELECT id FROM '.self::table()." WHERE status IN ('scheduled','awaiting_connection','execution_disabled') ORDER BY id LIMIT 100");
        foreach($rows as $id){try{self::process((int)$id);}catch(Throwable $e){error_log('Creator distribution processing: '.$e->getMessage());}}
        // A process that stopped after claiming a job must be reconciled, never resent blindly.
        $wpdb->query('UPDATE '.self::table()." SET status='recovery_required',note='Interrupted transfer; reconcile with Stripe before retrying.' WHERE status='processing' AND attempted_at < DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 HOUR)");
    }
    public static function execution_enabled($live){return $live?(defined('KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_LIVE')&&KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_LIVE):(defined('KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_TEST')&&KOOPO_CREATOR_DISTRIBUTIONS_EXECUTE_TEST);}
    /** Provider injection is used only by trusted PHP integration tests, never a REST input. */
    public static function process($id,$provider=null){
        global $wpdb;$t=self::table();$ok=false;self::lock();$row=null;
        try{
            $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id),ARRAY_A);
            if(!$row||!in_array($row['status'],['scheduled','awaiting_connection','execution_disabled'],true)){$ok=true;return;}
            if((int)get_option('koopo_is_revenue_sharing_enabled',0)!==1){$ok=true;return;}
            if(!$provider){
                if(!class_exists('Koopo_Wallet_Creator_Income')){$ok=true;return;}
                $mode=Koopo_Wallet_Creator_Income::stripe_live();
                if(!self::execution_enabled($mode)){self::check($wpdb->update($t,['status'=>'execution_disabled','note'=>'Prepared for beta testing. No funds will be sent.'],['id'=>$id]));$ok=true;return;}
                $provider=Koopo_Wallet_Creator_Income::distribution_provider((int)$row['author_id']);
            }
            if(empty($provider['ready'])){self::check($wpdb->update($t,['status'=>'awaiting_connection','note'=>'Finish Stripe setup to receive your monthly distribution.'],['id'=>$id]));$ok=true;return;}
            $paid=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.$wpdb->prefix.'koopo_is_revenue_payments WHERE author_id=%d AND month=%s',$row['author_id'],gmdate('Y-m')));
            if($paid){$ok=true;return;}
            self::check($wpdb->update($t,['status'=>'processing','destination'=>$provider['account'],'mode'=>!empty($provider['live'])?'live':'test','attempted_at'=>current_time('mysql',true),'note'=>''],['id'=>$id]));$ok=true;
        }finally{self::release($ok);}
        if(!$row||empty($provider['ready']))return;
        try{
            $result=call_user_func($provider['send'],['amount'=>(int)$row['amount_minor'],'currency'=>'usd','destination'=>$provider['account'],'transfer_group'=>'creator-monthly-'.$row['public_id'],'metadata'=>['creator_distribution_id'=>$row['public_id']]],'creator-monthly-'.$row['public_id']);
            $result=is_object($result)&&method_exists($result,'toArray')?$result->toArray():(array)$result;
            if(!preg_match('/^tr_[A-Za-z0-9]+$/D',$result['id']??'') || (int)($result['amount']??0)!==(int)$row['amount_minor'] || ($result['currency']??'')!=='usd' || ($result['destination']??'')!==$provider['account'] || ($result['transfer_group']??'')!=='creator-monthly-'.$row['public_id'] || ($result['metadata']['creator_distribution_id']??'')!==$row['public_id'] || !array_key_exists('livemode',$result) || (bool)$result['livemode']!==!empty($provider['live']))throw new RuntimeException('Stripe response requires reconciliation.');
            self::settle($id,$result['id']);
        }catch(Throwable $e){$values=['status'=>'recovery_required','note'=>'Payment needs review before another attempt.'];if(!empty($result['id'])&&preg_match('/^tr_[A-Za-z0-9]+$/D',$result['id']))$values['provider_ref']=$result['id'];$wpdb->update($t,$values,['id'=>$id]);}
    }
    private static function settle($id,$reference){
        global $wpdb;$t=self::table();$ok=false;self::lock();
        try{
            $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE id=%d",$id),ARRAY_A);
            if(!$r||$r['status']!=='processing')throw new RuntimeException('Distribution state changed.');
            self::check($wpdb->insert($wpdb->prefix.'koopo_is_revenue_payments',['author_id'=>$r['author_id'],'month'=>gmdate('Y-m'),'amount_minor'=>$r['amount_minor'],'payment_ref'=>$reference,'created_at'=>current_time('mysql',true)]));
            self::check($wpdb->update($t,['status'=>'distributed','provider_ref'=>$reference,'completed_at'=>current_time('mysql',true),'note'=>'Transferred to Stripe. Bank arrival follows your Stripe payout schedule.'],['id'=>$id]));$ok=true;
        }finally{self::release($ok);}
    }
}
