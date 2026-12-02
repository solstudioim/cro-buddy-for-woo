<?php
/** Direct-checkout funnels: session-bound direct checkout intents. @package CROBuddy */
namespace CROBuddy;
defined( 'ABSPATH' ) || exit;
final class Funnels {
 const SCHEMA = '1';
 public static function table(): string { global $wpdb; return $wpdb->prefix . 'crobuddy_funnel_runs'; }
 public static function register(): void {
  add_shortcode('crobuddy_funnel',[self::class,'shortcode']);
  foreach(['wp_ajax_crobuddy_funnel_entry','wp_ajax_nopriv_crobuddy_funnel_entry'] as $hook){add_action($hook,[self::class,'entry_ajax']);}
  foreach(['admin_post_crobuddy_funnel_continue','admin_post_nopriv_crobuddy_funnel_continue'] as $hook){add_action($hook,[self::class,'continue_post']);}
  add_action('template_redirect',[self::class,'confirmation'],1);
  add_action('template_redirect',[self::class,'continue_storefront'],1);
  add_action('template_redirect',[self::class,'verify_checkout_cart'],4);
  add_action('crobuddy_funnel_cleanup',[self::class,'cleanup']);
  if(is_admin() || (defined('WP_CLI') && WP_CLI)){require_once __DIR__.'/admin-funnels.php';FunnelAdmin::register();}
 }
 public static function install(): void {
  if(!wp_next_scheduled('crobuddy_funnel_cleanup')){wp_schedule_event(time()+DAY_IN_SECONDS,'daily','crobuddy_funnel_cleanup');}
  if(get_option('crobuddy_funnel_schema')===self::SCHEMA){return;}
  global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$table=self::table();$collation=$wpdb->get_charset_collate();
  dbDelta("CREATE TABLE {$table} (
   run_key char(64) NOT NULL,
   owner_key char(64) NOT NULL,
   funnel_id char(36) NOT NULL,
   revision bigint unsigned NOT NULL,
   product_id bigint unsigned NOT NULL,
   quantity int unsigned NOT NULL,
   landing_id bigint unsigned NOT NULL,
   created_at datetime NOT NULL,
   expires_at datetime NOT NULL,
   add_state tinyint NOT NULL DEFAULT 0,
   PRIMARY KEY (run_key),
   KEY cleanup (created_at)
  ) {$collation};");
  if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))===$table){update_option('crobuddy_funnel_schema',self::SCHEMA,false);}
 }
 public static function definitions(): array { $items=get_option('crobuddy_funnels',[]);return is_array($items)?$items:[]; }
 public static function definition(string $id): ?array { return self::definitions()[$id]??Experiments::campaign_funnel($id); }
 public static function valid_id($id): bool { return is_string($id)&&1===preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$id); }
 public static function product(int $id,int $quantity,bool $allow_variation=false) {
  $p=wc_get_product($id);
  $valid_type=$p && $p->is_type('simple');
  if($p && $allow_variation && $p->is_type('variation')){
   $parent=wc_get_product($p->get_parent_id());
   $attributes=$p->get_variation_attributes();
   $valid_type=$parent && $parent->is_type('variable') && 'publish'===$parent->get_status() &&
    !get_post_field('post_password',$parent->get_id()) && $p->variation_is_active() && $p->variation_is_visible() && !empty($attributes);
   if($valid_type){
    foreach($parent->get_variation_attributes() as $name=>$choices){
     $value=$attributes['attribute_'.sanitize_title($name)]??'';
     if(''===$value || !in_array($value,$choices,true)){$valid_type=false;break;}
    }
   }
  }
  if(!$valid_type || $p->get_status()!=='publish' || !$p->is_purchasable() || !$p->is_in_stock() || $p->is_on_backorder($quantity) || !$p->has_enough_stock($quantity) || ($p->is_sold_individually()&&$quantity!==1)){
   return new \WP_Error('product',__('Choose an available fixed-price product with sufficient stock. A variation needs a specific value for every option.','cro-buddy'));
  }
  return $p;
 }
 public static function origin(string $url): string {
  $parts=wp_parse_url($url);
  if(!is_array($parts)||empty($parts['host'])||!in_array($parts['scheme']??'',array('http','https'),true)){return '';}
  return strtolower($parts['scheme'].'://'.$parts['host']).':'.($parts['port']??('https'===$parts['scheme']?443:80));
 }
 public static function row(string $key): ?array { global $wpdb;if(!preg_match('/^[a-f0-9]{64}$/D',$key)){return null;}return $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE run_key=%s',self::table(),$key),ARRAY_A)?:null; }
 private static function owner(): string { return hash_hmac('sha256',(string)WC()->session->get_customer_id(),wp_salt('auth')); }
 public static function cart(): void { if(!WC()->session || !WC()->cart){wc_load_cart();} }
 /** Token is returned in an uncached response, never embedded in a cacheable page or URL. */
 public static function entry(string $id,bool $landing=true) {
  if(!self::valid_id($id)){return new \WP_Error('invalid',__('Choose a valid funnel.','cro-buddy'));}
  if(get_option('crobuddy_funnel_schema')!==self::SCHEMA){return new \WP_Error('setup',__('Funnel storage is not ready. Ask the store administrator to open Custom funnels.','cro-buddy'));}
  $f=self::definition($id);if(!$f || $f['status']!=='published'){return new \WP_Error('unavailable',__('This funnel is not currently available.','cro-buddy'));}
  $landing_page=get_post($f['landing_id']);$checkout_page=get_post(wc_get_page_id('checkout'));
  if(!$landing_page||$landing_page->post_status!=='publish'||$landing_page->post_password||!$checkout_page||$checkout_page->post_status!=='publish'||$checkout_page->post_password||Funnels::origin(wc_get_checkout_url())!==Funnels::origin(home_url('/'))){return new \WP_Error('page',__('The landing page or native checkout is unavailable. Contact the store.','cro-buddy'));}
  $product=self::product((int)$f['product_id'],(int)$f['quantity'],true);if(is_wp_error($product)){return $product;}
  self::cart();$previous=WC()->session->get('crobuddy_funnel_intent');
  if(is_array($previous)&&($previous['id']??'')===$id && (int)($previous['revision']??0)===(int)$f['revision']){
   $old=self::row(hash('sha256',(string)$previous['token']));
   if($old && $old['owner_key']===self::owner() && strtotime($old['expires_at'].' UTC')>time() && (int)$old['add_state']===0){
    
    return ['token'=>$previous['token'],'existing_cart'=>!WC()->cart->is_empty()];}
  }
  $token=bin2hex(random_bytes(32));$key=hash('sha256',$token);$now=gmdate('Y-m-d H:i:s');
  global $wpdb;$ok=$wpdb->insert(self::table(),['run_key'=>$key,'owner_key'=>self::owner(),'funnel_id'=>$id,'revision'=>$f['revision'],'product_id'=>$f['product_id'],'quantity'=>$f['quantity'],'landing_id'=>$f['landing_id'],'created_at'=>$now,'expires_at'=>gmdate('Y-m-d H:i:s',time()+30*MINUTE_IN_SECONDS)]);
  if(!$ok){return new \WP_Error('storage',__('The checkout link could not be prepared. Try again.','cro-buddy'));}
  crobuddy_measure_journey_step('funnel:'.$id.':'.$f['revision'],'prepared',$key);
  WC()->session->set('crobuddy_funnel_intent',['id'=>$id,'revision'=>$f['revision'],'token'=>$token]);WC()->session->set_customer_session_cookie(true);WC()->session->save_data();
  return ['token'=>$token,'existing_cart'=>!WC()->cart->is_empty()];
 }
 /** Validate a same-origin POST; an unguessable intent additionally binds mutations to the Woo session. */
 public static function same_origin(): bool {
  $origin=$_SERVER['HTTP_ORIGIN']??'';if(!is_string($origin)||!$origin){return false;}
  return ''!==self::origin($origin)&&self::origin($origin)===self::origin(home_url('/'));
 }
 public static function entry_ajax(): void {
  nocache_headers();if('POST'!==($_SERVER['REQUEST_METHOD']??'')||!self::same_origin()){wp_send_json_error(['message'=>__('Open this form from the store.','cro-buddy')],403);}
  $id=is_string($_POST['funnel']??null)?sanitize_text_field(wp_unslash($_POST['funnel'])):'';
  $f=self::definition($id);$raw_referer=wp_get_raw_referer()?:'';$referer=wp_parse_url($raw_referer);$landing=$f?wp_parse_url(get_permalink($f['landing_id'])):null;
  if(!$f||((!empty($f['campaign_only'])||!is_array($referer)||!is_array($landing)||($referer['path']??'/')!==($landing['path']??'/'))&&!Experiments::valid_landing_referrer($raw_referer,$id))){wp_send_json_error(['message'=>__('Use the configured landing page.','cro-buddy')],400);}
  $rate='crobuddy_funnel_rate_'.substr(hash_hmac('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown').'|'.gmdate('YmdHi'),wp_salt('nonce')),0,32);$count=(int)get_transient($rate);if($count>=30){wp_send_json_error(['message'=>__('Please try again shortly.','cro-buddy')],429);}set_transient($rate,$count+1,MINUTE_IN_SECONDS);
  $result=self::entry($id,true);if(is_wp_error($result)){wp_send_json_error(['message'=>$result->get_error_message()],400);}wp_send_json_success($result);
 }
 /** Atomic claim prevents duplicate cart mutations, including concurrent/replayed submissions. */
 public static function continue_intent(string $token) {
  if(!preg_match('/^[a-f0-9]{64}$/D',$token)){return new \WP_Error('intent',__('Prepare a fresh checkout form.','cro-buddy'));}
  self::cart();$key=hash('sha256',$token);$r=self::row($key);
  if(!$r || !hash_equals($r['owner_key'],self::owner()) || strtotime($r['expires_at'].' UTC')<time()){return new \WP_Error('intent',__('This checkout form expired. Return to the landing page and try again.','cro-buddy'));}
  $f=self::definition($r['funnel_id']);if(!$f||$f['status']!=='published'||(int)$f['revision']!==(int)$r['revision']){return new \WP_Error('paused',__('This funnel is paused. Your existing cart is unchanged.','cro-buddy'));}
  if((int)$r['add_state']===2){return wc_get_checkout_url();}
  global $wpdb;
  $claimed=$wpdb->query($wpdb->prepare('UPDATE %i SET add_state=1 WHERE run_key=%s AND add_state=0',self::table(),$key));
  if($claimed!==1){return new \WP_Error('busy',__('This request was already handled or is still processing. Check your cart before trying a fresh form.','cro-buddy'));}
  $p=self::product((int)$r['product_id'],(int)$r['quantity'],true);
  if(is_wp_error($p)){$wpdb->update(self::table(),['add_state'=>3],['run_key'=>$key]);return $p;}
  try {
   $quantity=(int)$r['quantity'];
   $variation_id=$p->is_type('variation')?$p->get_id():0;
   $product_id=$variation_id?$p->get_parent_id():$p->get_id();
   $attributes=$variation_id?$p->get_variation_attributes():[];
   $valid=$variation_id
    ?apply_filters('woocommerce_add_to_cart_validation',true,$product_id,$quantity,$variation_id,$attributes)
    :apply_filters('woocommerce_add_to_cart_validation',true,$product_id,$quantity);
   $cart_data = array( '_crobuddy_funnel_run' => $key ) + Experiments::cart_assignment( $r );
   $cart_key = $valid ? WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes, $cart_data ) : false;
   if(!$cart_key){throw new \RuntimeException('Cart validation failed');}
   WC()->cart->calculate_totals();WC()->session->set('crobuddy_funnel_active',$key);WC()->session->set_customer_session_cookie(true);WC()->session->save_data();
   $wpdb->query($wpdb->prepare('UPDATE %i SET add_state=2 WHERE run_key=%s',self::table(),$key));
   crobuddy_measure_journey_step('funnel:'.$r['funnel_id'].':'.$r['revision'],'added',$key,'prepared');
   return wc_get_checkout_url();
  }catch(\Throwable $e){$wpdb->update(self::table(),['add_state'=>3],['run_key'=>$key]);return new \WP_Error('cart',__('The product could not be added. Review the cart notices and availability before trying a fresh form.','cro-buddy'));}
 }
 public static function continue_storefront(): void {
  if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && '1' === ( $_GET['crobuddy_funnel_submit'] ?? '' ) ) {
   self::continue_post();
  }
 }

 /** Refuse to open payment for a funnel order if its selected product disappeared. */
 public static function verify_checkout_cart(): void {
  if ( ! crobuddy_is_active_checkout() || ! WC()->session || ! WC()->cart ) {
   return;
  }
  $key = crobuddy_requested_funnel_run();
  if ( ! $key ) {
   return;
  }
  $run = self::row( $key );
  if ( ! $run || ! hash_equals( $run['owner_key'], self::owner() ) || (int) $run['add_state'] !== 2 || self::contains( $run ) ) {
   return;
  }
  nocache_headers();
  wc_add_notice( __( 'The campaign product did not stay in your cart. Review your basket before paying. You can return to the campaign page to try again.', 'cro-buddy' ), 'error' );
  wp_safe_redirect( wc_get_cart_url(), 303 );
  exit;
 }

 public static function continue_post(): void {
  nocache_headers();if('POST'!==($_SERVER['REQUEST_METHOD']??'')||!self::same_origin()){wp_die(esc_html__('Submit the form from this store.','cro-buddy'),'',403);}
  $token=is_string($_POST['intent']??null)?wp_unslash($_POST['intent']):'';$result=self::continue_intent($token);
  if(is_wp_error($result)){wp_die(esc_html($result->get_error_message()).' <a href="'.esc_url(wc_get_cart_url()).'">'.esc_html__('Review cart','cro-buddy').'</a>','',400);}
  wp_safe_redirect( crobuddy_campaign_checkout_url( hash( 'sha256', $token ) ), 303 );exit;
 }
 public static function cta_labels(): array {
  return array(
   'continue' => __( 'Continue to checkout', 'cro-buddy' ),
   'buy' => __( 'Buy now', 'cro-buddy' ),
   'grab' => __( 'Grab now', 'cro-buddy' ),
  );
 }

 public static function default_caption(): string {
  return __( 'Existing cart items will remain. Final totals are calculated at checkout.', 'cro-buddy' );
 }

 public static function shortcode( $attributes ): string {
  $a = shortcode_atts( array( 'id' => '', 'label' => '' ), $attributes );
  $f = self::definition( (string) $a['id'] );
  $shared = Experiments::shared_landing_funnel();
  if ( ! $f || 'published' !== $f['status'] ||
   ( $shared ? $shared !== $a['id'] : ! empty( $f['campaign_only'] ) || ! is_page( (int) $f['landing_id'] ) ) ) {
   return '';
  }

  $labels = self::cta_labels();
  $preset = $f['cta_preset'] ?? 'continue';
  $label = trim( $a['label'] );
  if ( '' === $label ) {
   $label = 'custom' === $preset ? ( $f['cta_label'] ?? $labels['continue'] ) : ( $labels[ $preset ] ?? $labels['continue'] );
  }
  $caption = $f['cta_caption'] ?? self::default_caption();
  // Use core button classes for block themes and the native button class for classic themes.
  wp_enqueue_style( 'wp-block-button' );
  wp_enqueue_style( 'crobuddy-funnel-cta', CROBUDDY_URL . 'assets/funnel-cta.css', array(), CROBUDDY_VERSION );
  wp_enqueue_script( 'crobuddy-funnel-cta', CROBUDDY_URL . 'assets/funnel-cta.js', array(), CROBUDDY_VERSION, true );
  ob_start();
  ?>
  <div class="crobuddy-funnel-cta" data-funnel="<?php echo esc_attr( $a['id'] ); ?>" data-entry="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
   <div class="wp-block-buttons">
    <form class="wp-block-button" method="post" action="<?php echo esc_url( add_query_arg( 'crobuddy_funnel_submit', '1', home_url( '/' ) ) ); ?>" hidden>
     <input type="hidden" name="action" value="crobuddy_funnel_continue">
     <input type="hidden" name="intent" value="">
     <button class="button wp-block-button__link wp-element-button" type="submit"><?php echo esc_html( $label ); ?></button>
    </form>
    <div class="wp-block-button">
     <a class="button wp-block-button__link wp-element-button" data-funnel-fallback href="<?php echo esc_url( add_query_arg( 'crobuddy_funnel', $a['id'], home_url( '/' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
    </div>
   </div>
   <?php if ( '' !== $caption ) : ?><p class="crobuddy-funnel-caption"><?php echo esc_html( $caption ); ?></p><?php endif; ?>
   <p role="status" aria-live="polite"></p>
  </div>
  <?php
  return ob_get_clean();
 }
 /** No-JS GET only prepares a confirmation form; it never changes cart quantities. */
 public static function confirmation(): void {
  if(!isset($_GET['crobuddy_funnel'])){return;}
  $id=is_string($_GET['crobuddy_funnel'])?sanitize_text_field(wp_unslash($_GET['crobuddy_funnel'])):'';nocache_headers();header('X-Robots-Tag: noindex, nofollow');$entry=self::entry($id,false);
  if(is_wp_error($entry)){wp_die(esc_html($entry->get_error_message()),'',400);}
  $f=self::definition($id);$product=wc_get_product($f['product_id']);
  $message = sprintf(
   /* translators: 1: product quantity, 2: product name. */
   __( 'Add %1$d × %2$s to your existing cart and continue to checkout. Other cart items stay in your cart. Final costs are calculated at checkout.', 'cro-buddy' ),
   $f['quantity'],
   $product->get_name()
  );
  $action = add_query_arg( 'crobuddy_funnel_submit', '1', home_url( '/' ) );
  $html = '<p>' . esc_html( $message ) . '</p>'
   . '<form method="post" action="' . esc_url( $action ) . '">'
   . '<input type="hidden" name="action" value="crobuddy_funnel_continue">'
   . '<input type="hidden" name="intent" value="' . esc_attr( $entry['token'] ) . '">'
   . '<button type="submit">' . esc_html__( 'Add and continue', 'cro-buddy' ) . '</button></form>';
  $allowed = array(
   'p' => array(),
   'form' => array( 'method' => true, 'action' => true ),
   'input' => array( 'type' => true, 'name' => true, 'value' => true ),
   'button' => array( 'type' => true ),
  );
  wp_die( wp_kses( $html, $allowed ), esc_html__( 'Confirm checkout', 'cro-buddy' ), array( 'response' => 200 ) );
 }
 /** Funnel cart lines retain their scope when WooCommerce refreshes the session. */
 public static function cart_run_keys(): array {
  if ( ! WC()->cart ) {
   return array();
  }
  $keys = array();
  foreach ( WC()->cart->get_cart() as $item ) {
   $key = $item['_crobuddy_funnel_run'] ?? null;
   if ( is_string( $key ) && preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
    $keys[ $key ] = $key;
   }
  }
  return array_reverse( array_values( $keys ) );
 }

 public static function has_funnel_cart(): bool {
  if ( ! WC()->cart ) {
   return false;
  }
  foreach ( WC()->cart->get_cart() as $item ) {
   foreach ( array( '_crobuddy_funnel_run', '_pot_funnel_run' ) as $field ) {
    if ( is_string( $item[ $field ] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $item[ $field ] ) ) {
     return true;
    }
   }
  }
  return false;
 }
 public static function active(): ?array {
  if ( ! WC()->session || ! WC()->cart ) {
   return null;
  }
  $keys = self::cart_run_keys();
  $current = WC()->session->get( 'crobuddy_funnel_active' );
  if ( is_string( $current ) && in_array( $current, $keys, true ) ) {
   $keys = array_unique( array_merge( array( $current ), $keys ) );
  }
  foreach ( $keys as $key ) {
   $run = self::row( $key );
   if ( $run && hash_equals( $run['owner_key'], self::owner() ) && 2 === (int) $run['add_state'] &&
    strtotime( $run['created_at'] . ' UTC' ) > time() - DAY_IN_SECONDS && self::contains( $run ) ) {
    if ( $key !== $current ) {
     WC()->session->set( 'crobuddy_funnel_active', $key );
    }
    return $run;
   }
  }
  if ( is_string( $current ) ) {
   WC()->session->__unset( 'crobuddy_funnel_active' );
  }
  return null;
 }
 public static function contains(array $r): bool {
  if(!WC()->cart){return false;}foreach(WC()->cart->get_cart() as $item){if(($item['_crobuddy_funnel_run']??'')===$r['run_key']&&(int)(($item['variation_id']??0)?:$item['product_id'])===(int)$r['product_id']&&(int)$item['quantity']>=(int)$r['quantity']){return true;}}return false;
 }
 public static function cleanup(): void {
  if (get_option('crobuddy_funnel_schema') !== self::SCHEMA) { return; }
  global $wpdb;
  $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s LIMIT 1000',self::table(),gmdate('Y-m-d H:i:s',time()-2*DAY_IN_SECONDS)));
 }
}
Funnels::register();
