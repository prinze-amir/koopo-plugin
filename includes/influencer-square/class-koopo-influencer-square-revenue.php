<?php
/** Monthly, evidence-backed article earnings. No wallet credits or transfers. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class Koopo_Influencer_Square_Revenue {
    const MINIMUM = 'koopo_is_payout_minimum';
    public static function boot() {
        add_action('init', array(__CLASS__, 'install'), 3);
        add_action('admin_post_koopo_is_revenue', array(__CLASS__, 'handle_admin'));
        add_action('rest_api_init', function() {
            register_rest_route('koopo/v1', '/influencer-square/earnings', array('methods'=>'GET', 'permission_callback'=>function(){return is_user_logged_in();}, 'callback'=>function($request){
                $author = get_current_user_id();
                if ($request->get_param('author_id') && current_user_can('manage_options')) { $author = absint($request->get_param('author_id')); }
                $response = rest_ensure_response(self::summary($author));
                $response->header('Cache-Control','private, no-store');
                return $response;
            }));
        });
        add_shortcode('koopo_creator_earnings', array(__CLASS__, 'shortcode'));
    }
    private static function table($suffix) { global $wpdb; return $wpdb->prefix.'koopo_is_revenue_'.$suffix; }
    public static function install() {
        if (get_option('koopo_is_revenue_schema') === '1') { return; }
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $b = self::table('batches'); $l = self::table('lines'); $p = self::table('payments');
        dbDelta("CREATE TABLE $b (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            provider varchar(20) NOT NULL,
            month char(7) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            share_bps int unsigned NOT NULL,
            pool_micros bigint unsigned NOT NULL,
            unassigned_micros bigint unsigned NOT NULL DEFAULT 0,
            evidence_ref varchar(255) NOT NULL,
            evidence_hash char(64) NOT NULL,
            evidence_json longtext NOT NULL,
            close_ref varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            closed_at datetime NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY provider_month (provider,month)
        ) ENGINE=InnoDB $c;");
        dbDelta("CREATE TABLE $l (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            batch_id bigint unsigned NOT NULL,
            post_id bigint unsigned NOT NULL,
            author_id bigint unsigned NOT NULL,
            amount_micros bigint unsigned NOT NULL,
            attribution varchar(16) NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY batch_post (batch_id,post_id),
            KEY author_batch (author_id,batch_id)
        ) ENGINE=InnoDB $c;");
        dbDelta("CREATE TABLE $p (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            author_id bigint unsigned NOT NULL,
            month char(7) NOT NULL,
            amount_minor bigint unsigned NOT NULL,
            payment_ref varchar(191) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY payment_ref (payment_ref),
            UNIQUE KEY author_month (author_id,month)
        ) ENGINE=InnoDB $c;");
        if ($wpdb->get_var("SHOW TABLES LIKE '$p'") === $p && $wpdb->get_var("SHOW TABLES LIKE '$l'") === $l && $wpdb->get_var("SHOW TABLES LIKE '$b'") === $b) { update_option('koopo_is_revenue_schema','1',false); }
    }
    public static function month($value) {
        if (!is_string($value) || !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$value)) { throw new InvalidArgumentException('Use a month in YYYY-MM format.'); }
        return $value;
    }
    /** USD decimal input, no binary-float multiplication in stored money. */
    public static function micros($value) {
        if (!is_scalar($value) || !preg_match('/^(\d{1,7})(?:\.(\d{1,6}))?$/D',trim((string)$value),$m)) { throw new InvalidArgumentException('Use a non-negative USD amount with up to six decimal places.'); }
        return (int)$m[1]*1000000 + (int)str_pad($m[2]??'',6,'0');
    }
    /** Largest remainder keeps the allocation equal to the documented pool. */
    public static function allocate($amount,$weights) {
        $total = array_sum($weights); $out=array(); $fractions=array(); $used=0;
        if ($total<=0) { return $out; }
        // Avoid overflow: quotient/remainder split; float used only for ranking bounded fractions.
        foreach($weights as $id=>$weight) {
            $value = $amount * ($weight / $total);
            $out[$id]=(int)floor($value); $fractions[$id]=$value-$out[$id]; $used += $out[$id];
        }
        arsort($fractions,SORT_NUMERIC);
        foreach(array_keys($fractions) as $id) { if ($used >= $amount) { break; } $out[$id]++; $used++; }
        if ($used !== $amount) { throw new RuntimeException('Allocation could not reconcile.'); }
        return $out;
    }
    private static function lock() {
        global $wpdb;
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',self::table('lock'))) !== '1') { throw new RuntimeException('Revenue is being updated. Retry shortly.'); }
        $wpdb->query('START TRANSACTION');
    }
    private static function unlock($commit) {
        global $wpdb; $wpdb->query($commit?'COMMIT':'ROLLBACK');
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',self::table('lock')));
    }
    private static function must($result) { if ($result === false) { throw new RuntimeException('Revenue database update failed. Nothing was saved.'); } }
    public static function import($provider,$month,$rows,$pool,$reference,$allocate=false,$raw=array()) {
        self::install(); self::month($month);
        if (!in_array($provider,array('koopo','google'),true) || !is_array($rows) || count($rows)>10000 || !$reference || strlen($reference)>255) { throw new InvalidArgumentException('Invalid provider, rows, or evidence reference.'); }
        $pool=self::micros($pool);
        if ($allocate && $provider!=='google') { throw new InvalidArgumentException('View allocation is only available for Google.'); }
        if (strlen(wp_json_encode($raw))>8*1024*1024) { throw new InvalidArgumentException('Evidence is too large.'); }
        global $wpdb; $b=self::table('batches'); $l=self::table('lines');
        self::lock(); $done=false;
        try {
            $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE provider=%s AND month=%s",$provider,$month),ARRAY_A);
            if ($old && $old['status']==='closed') { throw new RuntimeException('This monthly statement is closed. Historical earnings cannot be overwritten.'); }
            $owners=array();
            if ($old) { foreach($wpdb->get_results($wpdb->prepare("SELECT post_id,author_id FROM $l WHERE batch_id=%d",$old['id']),ARRAY_A) as $r){$owners[(int)$r['post_id']]=(int)$r['author_id'];} }
            $lines=array(); $direct=0;
            foreach($rows as $row) {
                $id=absint($row['post_id']??0);
                if (!$id && !empty($row['url'])) {
                    $url=(string)$row['url'];
                    if (strtolower((string)wp_parse_url($url,PHP_URL_HOST)) !== strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST))) { throw new InvalidArgumentException('Imported page URL belongs to another site.'); }
                    $id=url_to_postid($url);
                }
                $post=$id?get_post($id):null;
                if (!$post || $post->post_type!=='post' || $post->post_status!=='publish') { throw new InvalidArgumentException('Every imported row must map to a published blog post on this site.'); }
                $amount=self::micros($row['revenue']??'');
                if (isset($lines[$id])) { throw new InvalidArgumentException('Duplicate post in monthly input; aggregate source rows first.'); }
                $lines[$id]=array('post_id'=>$id,'author_id'=>$owners[$id]??(int)$post->post_author,'amount_micros'=>$amount,'attribution'=>'direct');
                $direct+=$amount;
            }
            if ($direct>$pool) { throw new InvalidArgumentException('Post revenue exceeds the documented blog revenue pool.'); }
            $remaining=$pool-$direct;
            if ($allocate && $remaining>0) {
                $stats=$wpdb->prefix.'koopo_is_daily_stats';
                $start=$month.'-01'; $end=gmdate('Y-m-d',strtotime($start.' +1 month'));
                $weights=array();
                $stats_rows=$wpdb->get_results($wpdb->prepare("SELECT s.post_id,p.post_author,SUM(s.qualified_views) AS views FROM $stats s JOIN {$wpdb->posts} p ON p.ID=s.post_id WHERE s.stat_date >= %s AND s.stat_date < %s AND p.post_type='post' AND p.post_status='publish' GROUP BY s.post_id,p.post_author HAVING views>0",$start,$end),ARRAY_A);
                if ($wpdb->last_error) { throw new RuntimeException('Monthly view evidence is unavailable.'); }
                foreach($stats_rows as $r) { if (!isset($lines[(int)$r['post_id']])) { $weights[(int)$r['post_id']]=(int)$r['views']; $owners[(int)$r['post_id']]=$owners[(int)$r['post_id']]??(int)$r['post_author']; } }
                foreach(self::allocate($remaining,$weights) as $id=>$amount) { $lines[$id]=array('post_id'=>$id,'author_id'=>$owners[$id],'amount_micros'=>$amount,'attribution'=>'allocated'); }
            }
            $assigned=array_sum(array_column($lines,'amount_micros'));
            $evidence=wp_json_encode(array('rows'=>$rows,'raw'=>$raw,'allocation'=>$allocate?'qualified_article_views_missing_posts':'none','currency'=>'USD','month'=>$month));
            $values=array('provider'=>$provider,'month'=>$month,'share_bps'=>$old?(int)$old['share_bps']:(int)round(min(100,max(0,(float)get_option('koopo_is_creator_share_percent',40)))*100),'pool_micros'=>$pool,'unassigned_micros'=>$pool-$assigned,'evidence_ref'=>sanitize_text_field($reference),'evidence_hash'=>hash('sha256',$evidence),'evidence_json'=>$evidence,'updated_at'=>current_time('mysql',true));
            if ($old) { self::must($wpdb->update($b,$values,array('id'=>$old['id']))); $batch=(int)$old['id']; self::must($wpdb->delete($l,array('batch_id'=>$batch))); }
            else { $values['created_at']=current_time('mysql',true); self::must($wpdb->insert($b,$values)); $batch=(int)$wpdb->insert_id; }
            foreach($lines as $line) { $line['batch_id']=$batch; self::must($wpdb->insert($l,$line)); }
            $done=true; return $batch;
        } finally { self::unlock($done); }
    }
    public static function close($id,$reference) {
        global $wpdb; self::lock(); $done=false;
        try {
            $b=self::table('batches'); $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM $b WHERE id=%d",$id),ARRAY_A);
            if (!$row || !$reference || strlen($reference)>255) { throw new InvalidArgumentException('A reconciliation reference is required.'); }
            if ($row['month']>=gmdate('Y-m') || (int)$row['unassigned_micros']>0) { throw new RuntimeException('Only completed months with fully attributed revenue can close.'); }
            if ($row['status']!=='closed') { self::must($wpdb->update($b,array('status'=>'closed','close_ref'=>sanitize_text_field($reference),'closed_at'=>current_time('mysql',true)),array('id'=>$id))); }
            $done=true;
        } finally { self::unlock($done); }
    }
    private static function earnings_rows($author) {
        global $wpdb; $b=self::table('batches'); $l=self::table('lines');
        return $wpdb->get_results($wpdb->prepare("SELECT b.id,b.provider,b.month,b.status,b.share_bps,b.evidence_ref,b.updated_at,l.post_id,l.amount_micros,l.attribution FROM $l l JOIN $b b ON b.id=l.batch_id WHERE l.author_id=%d ORDER BY b.month DESC,b.provider,l.post_id",$author),ARRAY_A);
    }
    public static function summary($author) {
        self::install(); global $wpdb; $rows=self::earnings_rows($author); $groups=array();
        $articles=array(); $pending=0; $closed=0; $allocated=0;
        foreach($rows as $r) {
            $key=$r['id']; if (!isset($groups[$key])) { $groups[$key]=array('micros'=>0,'row'=>$r); }
            $groups[$key]['micros']+=(int)$r['amount_micros'];
            $articles[]=array('post_id'=>(int)$r['post_id'],'title'=>get_the_title($r['post_id']),'provider'=>$r['provider'],'month'=>$r['month'],'publisher_revenue'=>(int)$r['amount_micros']/1000000,'creator_share'=>(int)$r['amount_micros']*(int)$r['share_bps']/10000000000,'attribution'=>$r['attribution'],'status'=>$r['status'],'share_percent'=>(int)$r['share_bps']/100,'source'=>$r['evidence_ref']);
            if ($r['attribution']==='allocated') { $allocated+=(int)$r['amount_micros']; }
        }
        foreach($groups as $group) { $minor=intdiv($group['micros']*(int)$group['row']['share_bps'],10000); if ($group['row']['status']==='closed') { $closed+=$minor; } else { $pending+=$minor; } }
        $paid=(int)$wpdb->get_var($wpdb->prepare('SELECT COALESCE(SUM(amount_minor),0) FROM '.self::table('payments').' WHERE author_id=%d',$author));
        $closed=intdiv($closed,10000); $pending=intdiv($pending,10000);
        $minimum=(int)round((float)get_option(self::MINIMUM,100)*100); $balance=max(0,$closed-$paid);
        $reserved=class_exists('Koopo_Creator_Distributions')?Koopo_Creator_Distributions::reserved($author):0; $available=max(0,$balance-$reserved);
        $paid_this_month=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table('payments').' WHERE author_id=%d AND month=%s',$author,gmdate('Y-m')));
        return array('currency'=>'USD','schedule'=>'monthly','minimum'=>$minimum/100,'pending'=>$pending/100,'approved_balance'=>$balance/100,'scheduled'=>$reserved/100,'available_for_distribution'=>$available/100,'distribution_mode'=>'automatic_monthly','paid'=>$paid/100,'payout_eligible'=> (int)get_option('koopo_is_revenue_sharing_enabled',1)===1 && $available>0 && $available>=$minimum && !$paid_this_month && !$reserved,'allocated_publisher_revenue'=>$allocated/1000000,'articles'=>$articles,'aura'=>self::aura($author));
    }
    public static function aura($author) {
        global $wpdb; $table=$wpdb->prefix.'koopo_aura_events'; $out=array('delivered'=>0,'pending'=>0,'failed'=>0);
        if (get_option('koopo_wallet_aura_schema')!=='2') { return $out; }
        $rows=$wpdb->get_results($wpdb->prepare("SELECT status,SUM(amount) AS amount FROM $table WHERE user_id=%d AND rule_group='content' AND JSON_VALID(payload) AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.event_type'))='post_publish' AND status IN ('delivered','pending','processing','admission','admitting','failed') GROUP BY status",$author),ARRAY_A);
        foreach((array)$rows as $row) { $status=$row['status']==='delivered'?'delivered':($row['status']==='failed'?'failed':'pending'); $out[$status]+=(int)$row['amount']; }
        return $out;
    }
    public static function record_payment($author,$amount,$reference) {
        global $wpdb; self::lock(); $done=false;
        try {
            if (!$reference || strlen($reference)>191) { throw new InvalidArgumentException('Use the existing payment provider reference.'); }
            $p=self::table('payments');
            $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM $p WHERE payment_ref=%s",$reference),ARRAY_A);
            $minor=(int)round(self::micros($amount)/10000);
            if ($existing) { if ((int)$existing['author_id']!==$author || (int)$existing['amount_minor']!==$minor) { throw new RuntimeException('Payment reference already belongs to a different payment.'); } $done=true; return; }
            $s=self::summary($author);
            if (!$s['payout_eligible'] || $minor<=0 || $minor!==(int)round($s['approved_balance']*100)) { throw new RuntimeException('Only the full eligible monthly balance can be recorded, once per month.'); }
            self::must($wpdb->insert($p,array('author_id'=>$author,'month'=>gmdate('Y-m'),'amount_minor'=>$minor,'payment_ref'=>$reference,'created_at'=>current_time('mysql',true))));
            $done=true;
        } finally { self::unlock($done); }
    }
    public static function shortcode($atts=array()) {
        if (!is_user_logged_in()) { return '<p>Log in to view creator earnings.</p>'; }
        $author=get_current_user_id(); if (!empty($atts['author_id']) && current_user_can('manage_options')) { $author=absint($atts['author_id']); }
        $s=self::summary($author); $show_cash=(int)get_option('koopo_is_revenue_sharing_enabled',1)===1 || current_user_can('manage_options');
        wp_enqueue_style('koopo-influencer-square-dashboard',plugins_url('assets/influencer-square-dashboard.css',__FILE__),array(),'2.80.6');
        if (!headers_sent()) { nocache_headers(); }
        do_action('litespeed_control_set_nocache','Private creator earnings');
        ob_start(); ?>
        <section class="koopo-is-earnings"><p><a href="<?php echo esc_url(class_exists('Koopo_Wallet_Creator_Income')?Koopo_Wallet_Creator_Income::wallet_url():home_url('/wallet/')); ?>">View income and Stripe setup in Wallet</a></p><h3><?php esc_html_e('Your earnings and rewards','koopo'); ?></h3>
        <div class="koopo-is-dashboard__cards">
        <?php if ($show_cash) { foreach(array('Approved ad earnings'=>$s['approved_balance'],'Pending ad earnings'=>$s['pending'],'Ad revenue distributed'=>$s['paid']) as $label=>$value) { echo '<article class="koopo-is-dashboard__card"><h3>'.esc_html($label).'</h3><strong>'.esc_html('$'.number_format_i18n($value,2)).'</strong></article>'; } } ?>
        <article class="koopo-is-dashboard__card"><h3>Blog Aura earned</h3><strong><?php echo esc_html(number_format_i18n($s['aura']['delivered'])); ?></strong><p><?php echo esc_html($s['aura']['pending']); ?> pending delivery</p></article></div>
        <?php if ($show_cash) : ?>
        <p><?php echo esc_html('Ad profit is distributed automatically each month, with a $'.number_format_i18n($s['minimum'],2).' minimum. Smaller balances carry forward. '.(($s['scheduled']??0)>0?'Your monthly distribution is scheduled. No withdrawal request is needed.':($s['payout_eligible']?'Your approved balance meets the monthly distribution minimum. No withdrawal request is needed.':'Balances below the minimum carry forward until a later monthly distribution.'))); ?></p>
        <p>Google allocations use a documented revenue pool and article views; they are estimates of each article’s contribution. Aura Points are separate from cash and purchased Coins.</p>
        <div class="koopo-is-dashboard__table-wrap"><table class="koopo-is-dashboard__table"><thead><tr><th>Month</th><th>Article</th><th>Provider</th><th>Publisher revenue</th><th>Your share</th><th>Attribution</th><th>Status</th></tr></thead><tbody>
        <?php if (!$s['articles']) { echo '<tr><td colspan="7">No ad revenue statement has been imported yet. Missing reports are not zero earnings.</td></tr>'; }
        foreach($s['articles'] as $r) { echo '<tr><td>'.esc_html($r['month']).'</td><td>'.esc_html($r['title']).'</td><td>'.esc_html(ucfirst($r['provider'])).'</td><td>'.esc_html('$'.number_format_i18n($r['publisher_revenue'],4)).'</td><td>'.esc_html('$'.number_format_i18n($r['creator_share'],4)).'</td><td>'.esc_html($r['attribution']==='allocated'?'View-based allocation':'Direct post report').'</td><td>'.esc_html($r['status']==='closed'?'Approved':'Pending reconciliation').'</td></tr>'; } ?>
        </tbody></table></div><?php else : ?><p>Ad revenue sharing is currently disabled. Your blog Aura rewards are shown above.</p><?php endif; ?></section>
        <?php return ob_get_clean();
    }
    public static function fetch_google($month,$account) {
        self::month($month);
        if (!preg_match('/^pub-\d+$/D',$account)) { throw new InvalidArgumentException('Use your AdSense pub- account ID.'); }
        $class='KoopoAdsBridge\\Integrations\\Google\\GoogleOAuthClient'; $store='KoopoAdsBridge\\Support\\OptionStore';
        if (!class_exists($class) || !class_exists($store)) { throw new RuntimeException('Google reporting connection is unavailable in this Ads Bridge version. Import a monthly CSV instead.'); }
        $client=new $class(new $store()); $token=$client->access_token();
        if (is_wp_error($token)) { throw new RuntimeException('Connect Google in Ads Bridge before importing AdSense earnings.'); }
        $start=new DateTimeImmutable($month.'-01',new DateTimeZone('UTC')); $end=$start->modify('last day of this month');
        if ($start < new DateTimeImmutable('today -29 days',new DateTimeZone('UTC'))) { throw new RuntimeException('This month extends outside the Page URL 30-day window. Import a retained monthly CSV instead.'); }
        if ($end > new DateTimeImmutable('today',new DateTimeZone('UTC'))) { $end=new DateTimeImmutable('yesterday',new DateTimeZone('UTC')); }
        if ($end<$start) { throw new RuntimeException('There are no completed reporting days in this month yet.'); }
        $args=array('dateRange'=>'CUSTOM','currencyCode'=>'USD','reportingTimeZone'=>'ACCOUNT_TIME_ZONE','limit'=>100000,'startDate.year'=>(int)$start->format('Y'),'startDate.month'=>(int)$start->format('m'),'startDate.day'=>1,'endDate.year'=>(int)$end->format('Y'),'endDate.month'=>(int)$end->format('m'),'endDate.day'=>(int)$end->format('d'));
        $url='https://adsense.googleapis.com/v2/accounts/'.$account.'/reports:generate?'.http_build_query($args).'&dimensions=PAGE_URL&metrics=ESTIMATED_EARNINGS';
        $response=wp_remote_get($url,array('headers'=>array('Authorization'=>'Bearer '.$token),'timeout'=>45,'redirection'=>0));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) { throw new RuntimeException('Google report request failed. Check the account, connection, and API permissions.'); }
        $data=json_decode(wp_remote_retrieve_body($response),true);
        if (!is_array($data) || !isset($data['headers']) || (int)($data['totalMatchedRows']??0)>count($data['rows']??array())) { throw new RuntimeException('Google returned an invalid or truncated report.'); }
        $names=array_column($data['headers'],'name'); $ui=array_search('PAGE_URL',$names,true); $ei=array_search('ESTIMATED_EARNINGS',$names,true);
        if ($ui===false || $ei===false || ($data['headers'][$ei]['currencyCode']??'')!=='USD') { throw new RuntimeException('Google report must contain page URLs and USD estimated earnings.'); }
        $amounts=array(); $unmatched=array();
        foreach(($data['rows']??array()) as $r) {
            $url=$r['cells'][$ui]['value']??'';
            if (strtolower((string)wp_parse_url($url,PHP_URL_HOST))!==strtolower((string)wp_parse_url(home_url(),PHP_URL_HOST))) { continue; }
            $id=url_to_postid($url); $post=$id?get_post($id):null;
            if (!$post || $post->post_type!=='post' || $post->post_status!=='publish') { $unmatched[]=$url; continue; }
            $amounts[$id]=($amounts[$id]??0)+self::micros($r['cells'][$ei]['value']??'');
        }
        if (!$amounts) { throw new RuntimeException('Google returned no mapped blog earnings. No statement was saved.'); }
        $rows=array(); foreach($amounts as $id=>$amount) { $rows[]=array('post_id'=>$id,'revenue'=>self::decimal($amount)); }
        $data['import_context']=array('request'=>$args,'unmapped_urls'=>$unmatched,'coverage'=>'Reported mapped blog pages only; suppressed pages are unavailable.');
        return self::import('google',$month,$rows,self::decimal(array_sum($amounts)),'AdSense '.$account.' '.$month.' through '.$end->format('Y-m-d'),false,$data);
    }
    private static function decimal($micros) { return intdiv($micros,1000000).'.'.str_pad((string)($micros%1000000),6,'0',STR_PAD_LEFT); }
    public static function csv_rows($csv) {
        if (strlen($csv)>2*1024*1024) { throw new InvalidArgumentException('CSV is too large.'); }
        $stream=fopen('php://temp','r+'); fwrite($stream,$csv); rewind($stream);
        $head=fgetcsv($stream); if ($head!==array('post_id','url','revenue')) { fclose($stream); throw new InvalidArgumentException('CSV header must be post_id,url,revenue.'); }
        $rows=array();
        while(($row=fgetcsv($stream))!==false) { if ($row===array(null)) { continue; } if (count($row)!==3 || count($rows)>=10000) { fclose($stream); throw new InvalidArgumentException('Invalid or oversized CSV.'); } $rows[]=array_combine($head,$row); }
        fclose($stream); return $rows;
    }
    public static function handle_admin() {
        if (!current_user_can('manage_options')) { wp_die('Administrator access required.',403); }
        check_admin_referer('koopo_is_revenue');
        try {
            $op=sanitize_key($_POST['operation']??'');
            if ($op==='minimum') { $m=self::micros(wp_unslash($_POST['minimum']??'')); if ($m<10000 || $m%10000) { throw new InvalidArgumentException('Minimum must be at least $0.01 in whole cents.'); } update_option(self::MINIMUM,$m/1000000,false); }
            elseif ($op==='import') {
                self::import(sanitize_key($_POST['provider']??''),wp_unslash($_POST['month']??''),self::csv_rows(wp_unslash($_POST['csv']??'')),wp_unslash($_POST['pool']??''),wp_unslash($_POST['reference']??''),!empty($_POST['allocate']));
            } elseif ($op==='google') { self::fetch_google(wp_unslash($_POST['month']??''),wp_unslash($_POST['account']??'')); }
            elseif ($op==='koopo') { self::fetch_koopo(wp_unslash($_POST['month']??'')); }
            elseif ($op==='close') { if (empty($_POST['reconciled'])) { throw new InvalidArgumentException('Confirm reconciliation before closing.'); } self::close(absint($_POST['batch_id']??0),wp_unslash($_POST['reference']??'')); }
            
            else { throw new InvalidArgumentException('Unknown revenue action.'); }
            set_transient('koopo_is_revenue_notice_'.get_current_user_id(),array('success','Revenue records updated.'),60);
        } catch(Throwable $e) { set_transient('koopo_is_revenue_notice_'.get_current_user_id(),array('error',$e->getMessage()),60); }
        wp_safe_redirect(admin_url('admin.php?page=koopo-influencer-square')); exit;
    }
    private static function form_start($operation) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('koopo_is_revenue');
        echo '<input type="hidden" name="action" value="koopo_is_revenue"><input type="hidden" name="operation" value="'.esc_attr($operation).'">';
    }
    public static function render_admin() {
        if (!current_user_can('manage_options')) { return; } self::install(); global $wpdb;
        $notice=get_transient('koopo_is_revenue_notice_'.get_current_user_id()); delete_transient('koopo_is_revenue_notice_'.get_current_user_id());
        if ($notice) { echo '<div class="notice notice-'.esc_attr($notice[0]).'"><p>'.esc_html($notice[1]).'</p></div>'; }
        echo '<div class="koopo-is-panel"><h2>Monthly ad revenue statements</h2><p>Import publisher revenue, reconcile the completed month, then pay eligible creators once per month. Smaller balances carry forward. USD only. RPM forecasts never enter these balances.</p>';
        self::form_start('minimum'); echo '<label>Payout minimum $ <input name="minimum" type="number" min="0.01" step="0.01" value="'.esc_attr(get_option(self::MINIMUM,100)).'" required></label> <button class="button">Save minimum</button></form>';
        echo '<details><summary><h3 style="display:inline">Import a statement</h3></summary><p>Use one aggregated row per blog post. Pool must cover these blog posts only, not unrelated site revenue. Source reference must identify the retained provider report. Re-import replaces a pending statement; closed statements are immutable.</p>';
        self::form_start('import'); ?>
        <p><label>Provider <select name="provider"><option value="koopo">Koopo Ads</option><option value="google">Google AdSense</option></select></label> <label>Month <input type="month" name="month" required></label> <label>Blog revenue pool (USD) <input name="pool" type="number" min="0" step="0.000001" required></label></p>
        <p><label>Report reference <input name="reference" class="large-text" maxlength="255" required></label></p>
        <p><label>CSV <textarea name="csv" rows="6" class="large-text code" required>post_id,url,revenue</textarea></label></p>
        <p><label><input name="allocate" type="checkbox" value="1"> Google only: allocate the remaining documented blog revenue across posts missing direct rows, using this month's qualified article views. This is an estimate, not measured ad impressions.</label></p>
        <button class="button button-primary">Import pending statement</button></form></details>
        <?php self::form_start('google'); echo '<h3>Read Google earnings</h3><p>Uses the existing Ads Bridge Google connection. Page URL coverage is incomplete and limited to the last 30 days. Retain exports for older months.</p><input name="account" placeholder="pub-123456789" required> <input name="month" type="month" required> <button class="button">Import Google page report</button></form>';
        self::form_start('koopo'); echo '<h3>Read Koopo billed earnings</h3><p>Imports charges with signed post identity from the Ads service. Older unattributed charges are not guessed.</p><input name="month" type="month" required> <button class="button">Import Koopo charges</button></form>';
        $b=self::table('batches'); $rows=$wpdb->get_results("SELECT * FROM $b ORDER BY month DESC,provider LIMIT 48",ARRAY_A);
        echo '<h3>Statements</h3><table class="widefat striped"><thead><tr><th>Month / provider</th><th>Blog revenue</th><th>Unassigned</th><th>Share</th><th>Status / reconciliation</th></tr></thead><tbody>';
        foreach($rows as $r) {
            echo '<tr><td>'.esc_html($r['month'].' / '.$r['provider']).'<br>'.esc_html($r['evidence_ref']).'</td><td>$'.esc_html(number_format_i18n($r['pool_micros']/1000000,4)).'</td><td>$'.esc_html(number_format_i18n($r['unassigned_micros']/1000000,4)).'</td><td>'.esc_html($r['share_bps']/100).'%</td><td>';
            if ($r['status']==='closed') { echo 'Closed — '.esc_html($r['close_ref']); }
            else { self::form_start('close'); echo '<input type="hidden" name="batch_id" value="'.esc_attr($r['id']).'"><input name="reference" placeholder="Final statement reference" required><p><label><input name="reconciled" type="checkbox" required> I reconciled this blog pool with final publisher earnings and accept any labeled allocation.</label></p><button class="button">Approve completed month</button></form>'; }
            echo '</td></tr>';
        }
        echo '</tbody></table><h3>Automatic monthly distributions</h3><p>Eligible approved ad-profit balances are scheduled automatically once per calendar month. No creator withdrawal request is required. Amounts below the minimum carry forward. Stripe setup and provider execution must be ready before funds can be sent.</p>'; if(class_exists('Koopo_Creator_Distributions'))Koopo_Creator_Distributions::render_admin(); echo '</div>';
    }
    public static function fetch_koopo($month) {
        self::month($month);
        $store='KoopoAdsBridge\\Support\\OptionStore';
        if (!class_exists($store)) { throw new RuntimeException('Activate Koopo Ads Bridge first.'); }
        $settings=(new $store())->get_all(); $service=$settings['service'];
        $site=(string)($service['site_id']?:wp_parse_url(home_url(),PHP_URL_HOST));
        $path='/v1/bridge/revenue'; $body=wp_json_encode(array('siteId'=>$site,'month'=>$month)); $time=gmdate('c');
        $secret=defined('KOOPO_ADS_SYNC_SIGNING_SECRET')?(string)KOOPO_ADS_SYNC_SIGNING_SECRET:(string)($service['secret_key_reference']??'');
        if (!$secret) { throw new RuntimeException('Ads server signing is not configured.'); }
        $configured=trim((string)get_option('koopo_is_ads_revenue_api_url',''));
        $base=$configured?rtrim($configured,'/'):(defined('KOOPO_ADS_CONTROL_API_URL')?rtrim(KOOPO_ADS_CONTROL_API_URL,'/'):rtrim($service['ads_base_url']??'','/').'/control');
        $signature=hash_hmac('sha256',implode("\n",array('POST',$path,$time,$body)),$secret);
        $response=wp_remote_post($base.$path,array('body'=>$body,'headers'=>array('Content-Type'=>'application/json','X-Koopo-Signature'=>$signature,'X-Koopo-Timestamp'=>$time),'timeout'=>30,'redirection'=>0));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200 && wp_remote_retrieve_response_code($response)!==201) { throw new RuntimeException('Ads revenue endpoint is not available or authorized on this environment. No statement was saved.'); }
        $data=json_decode(wp_remote_retrieve_body($response),true);
        if (!is_array($data) || ($data['siteId']??'')!==$site || ($data['month']??'')!==$month || ($data['currency']??'')!=='USD' || !isset($data['rows']) || !array_key_exists('unattributedMinor',$data)) { throw new RuntimeException('Ads returned an invalid monthly report.'); }
        if ((int)$data['unattributedMinor']>0) { throw new RuntimeException('This Ads month contains unattributed charges. Use a reviewed, scoped CSV or a later fully attributed month.'); }
        $rows=array(); $total=0;
        foreach($data['rows'] as $r) { $minor=$r['amountMinor']; if (!is_int($minor) || $minor<0) { throw new RuntimeException('Invalid billed amount.'); } $total+=$minor; if (empty($r['authorId']) || (int)get_post_field('post_author',$r['postId'])!==(int)$r['authorId']) { throw new RuntimeException('An article changed ownership. Review the creator mapping before importing this month.'); } $rows[]=array('post_id'=>$r['postId'],'revenue'=>self::decimal($minor*10000)); }
        return self::import('koopo',$month,$rows,self::decimal($total*10000),'Koopo billed charges '.$month,false,$data);
    }
}
