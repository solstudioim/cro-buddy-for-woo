<?php
/** Bounded configuration and explicit local funnel reports. @package CROBuddy */
namespace CROBuddy;
defined('ABSPATH')||exit;
final class FunnelAdmin {
 public static function register(): void {add_action('admin_init',[self::class,'prepare_storage']);add_action('wp_ajax_crobuddy_funnels',[self::class,'ajax']);add_action('admin_enqueue_scripts',[self::class,'assets']);}
 public static function prepare_storage(): void {
  if(current_user_can('manage_woocommerce')&&isset($_GET['page'],$_GET['section'])&&'cro-buddy'===$_GET['page']&&'funnels'===$_GET['section']){
   Funnels::install();
  }
 }
 public static function config(array $i) {
  foreach(['name','landing_id','product_id','quantity','status','revision','id'] as $key){if(!is_string($i[$key]??null)&&!is_int($i[$key]??null)){return new \WP_Error('invalid',__('Check the funnel fields.','cro-buddy'));}}
  $name=sanitize_text_field($i['name']);if(!$name||strlen($name)>120||!Funnels::valid_id($i['id'])||!in_array($i['status'],['draft','published','paused'],true)){return new \WP_Error('invalid',__('Name the funnel and choose a valid status.','cro-buddy'));}
  foreach(['landing_id','product_id','quantity','revision'] as $key){if(!preg_match('/^\d{1,10}$/D',(string)$i[$key])){return new \WP_Error('invalid',__('Use the selectors and a valid quantity.','cro-buddy'));}}
  $quantity=(int)$i['quantity'];if($quantity<1||$quantity>10){return new \WP_Error('quantity',__('Quantity must be between 1 and 10.','cro-buddy'));}
  $page=get_post((int)$i['landing_id']);$excluded=[];foreach(['cart','checkout','myaccount','shop'] as $kind){$excluded[]=(int)get_option('woocommerce_'.$kind.'_page_id');}
  if(!$page||$page->post_type!=='page'||$page->post_status!=='publish'||$page->post_password||in_array($page->ID,$excluded,true)||!current_user_can('read_post',$page->ID)||Funnels::origin(get_permalink($page))!==Funnels::origin(home_url('/'))){return new \WP_Error('page',__('Choose a published, public local landing page, separate from cart, checkout, account and shop.','cro-buddy'));}
  $p=Funnels::product((int)$i['product_id'],$quantity,true);if(is_wp_error($p)){return $p;}
  foreach(Funnels::definitions() as $f){if($i['status']==='published'&&$f['status']==='published'&&$f['landing_id']===$page->ID&&$f['id']!==$i['id']){return new \WP_Error('overlap',__('Only one published funnel may use a landing page in this release.','cro-buddy'));}}
  $offer_ids=[];
  foreach(['upsell_product_id','downsell_product_id'] as $key){
   $value=$i[$key]??'0';
   if(!is_scalar($value)||!preg_match('/^\d{1,10}$/D',(string)$value)){return new \WP_Error('offer',__('Choose a valid optional offer product.','cro-buddy'));}
   $offer_ids[$key]=(int)$value;
   if($offer_ids[$key]&&($offer_ids[$key]===$p->get_id()||is_wp_error(Funnels::product($offer_ids[$key],1)))){return new \WP_Error('offer',__('Choose an eligible offer different from the base product.','cro-buddy'));}
  }
  if($offer_ids['downsell_product_id']&&(!$offer_ids['upsell_product_id']||$offer_ids['downsell_product_id']===$offer_ids['upsell_product_id'])){return new \WP_Error('offer',__('A downsell needs a different upsell product.','cro-buddy'));}
  $discounts = array();
  foreach ( array( 'upsell', 'downsell' ) as $step ) {
   $key = $step . '_discount';
   $value = $i[ $key ] ?? '';
   if ( ( ! is_int( $value ) && ! is_string( $value ) ) ||
    ( '' !== $value && ( ! preg_match( '/^\d{1,3}$/D', (string) $value ) || (int) $value > 100 ) ) ) {
    return new \WP_Error( 'discount', __( 'Enter a whole-number discount from 0 to 100 for each offer.', 'cro-buddy' ) );
   }
   $discounts[ $key ] = $offer_ids[ $step . '_product_id' ] ? (int) $value : 0;
  }
  $preset = $i['cta_preset'] ?? 'continue';
  $label = $i['cta_label'] ?? '';
  $caption = $i['cta_caption'] ?? Funnels::default_caption();
  if ( ! is_string( $preset ) || ! is_string( $label ) || ! is_string( $caption ) ||
   ! in_array( $preset, array_merge( array_keys( Funnels::cta_labels() ), array( 'custom' ) ), true ) ) {
   return new \WP_Error( 'cta', __( 'Check the call-to-action fields.', 'cro-buddy' ) );
  }
  $label = sanitize_text_field( $label );
  $caption = sanitize_text_field( $caption );
  if ( ( 'custom' === $preset && '' === $label ) || preg_match( '/^.{0,60}$/usD', $label ) !== 1 || preg_match( '/^.{0,240}$/usD', $caption ) !== 1 ) {
   return new \WP_Error( 'cta', __( 'Give a custom button a label of up to 60 characters. Keep the caption to 240 characters.', 'cro-buddy' ) );
  }
  return ['id'=>$i['id'],'name'=>$name,'landing_id'=>$page->ID,'landing_name'=>get_the_title($page),'product_id'=>$p->get_id(),'product_name'=>$p->get_name(),'upsell_product_name'=>$offer_ids['upsell_product_id']?get_the_title($offer_ids['upsell_product_id']):'','downsell_product_name'=>$offer_ids['downsell_product_id']?get_the_title($offer_ids['downsell_product_id']):'','quantity'=>$quantity,'upsell_product_id'=>$offer_ids['upsell_product_id'],'downsell_product_id'=>$offer_ids['downsell_product_id'],'upsell_discount'=>$discounts['upsell_discount'],'downsell_discount'=>$discounts['downsell_discount'],'cta_preset'=>$preset,'cta_label'=>$label,'cta_caption'=>$caption,'status'=>$i['status'],'revision'=>(int)$i['revision']+1];
 }
 public static function dispatch(array $i) {
  if(!current_user_can('manage_woocommerce')||'POST'!==($_SERVER['REQUEST_METHOD']??'')||!is_string($i['_wpnonce']??null)||!wp_verify_nonce($i['_wpnonce'],'crobuddy_funnels')){return new \WP_Error('forbidden',__('Reload and sign in with store-management access.','cro-buddy'));}
  $op=$i['operation']??'';if(!is_string($op)){return new \WP_Error('operation',__('Choose an action.','cro-buddy'));}
  if($op==='list'){return ['definitions'=>array_values(Funnels::definitions())];}
  if($op==='search'){
   $term=$i['term']??'';$kind=$i['kind']??'';if(!is_string($term)||strlen($term)>100||!in_array($kind,['landing_id','product_id','upsell_product_id','downsell_product_id'],true)){return new \WP_Error('search',__('Check the search.','cro-buddy'));}
   if(strlen(trim($term))<2 && !('product_id'===$kind && ctype_digit(trim($term)))){return ['items'=>[]];}
   $posts=get_posts(['post_type'=>$kind==='landing_id'?'page':'product','post_status'=>'publish','has_password'=>false,'s'=>sanitize_text_field($term),'search_columns'=>['post_title'],'posts_per_page'=>15,'fields'=>'ids','no_found_rows'=>true,'update_post_meta_cache'=>false,'update_post_term_cache'=>false]);$items=[];
   if('product_id'===$kind && ctype_digit(trim($term))){
    $candidate=absint($term);
    if($candidate && !in_array($candidate,$posts,true)){$posts[]=$candidate;}
   }
   foreach($posts as $id){if(!current_user_can('read_post',$id)){continue;}if($kind!=='landing_id'&&is_wp_error(Funnels::product($id,1,'product_id'===$kind))){continue;}$items[]=['id'=>$id,'label'=>get_the_title($id)];}return ['items'=>$items];
  }
  if($op!=='save'){return new \WP_Error('operation',__('Unsupported action.','cro-buddy'));}
  $all=Funnels::definitions();$raw=maybe_serialize($all);$f=self::config($i);if(is_wp_error($f)){return $f;}$old=$all[$f['id']]??null;
  if(($old['revision']??0)!==(int)$i['revision']){return new \WP_Error('conflict',__('This definition changed in another tab. Reload before saving.','cro-buddy'));}
  if(!$old&&count($all)>=25){return new \WP_Error('limit',__('This pilot supports up to 25 funnel definitions.','cro-buddy'));}
  $all[$f['id']]=$f;add_option('crobuddy_funnels',[], '',false);global $wpdb;
  $changed=$wpdb->update($wpdb->options,['option_value'=>maybe_serialize($all)],['option_name'=>'crobuddy_funnels','option_value'=>$raw],['%s'],['%s','%s']);wp_cache_delete('crobuddy_funnels','options');
  if($changed!==1){return new \WP_Error('conflict',__('A definition changed while saving. Reload and try again.','cro-buddy'));}
  return ['definition'=>$f,'shortcode'=>'[crobuddy_funnel id="'.$f['id'].'"]','landing_url'=>get_permalink($f['landing_id'])];
 }
 public static function ajax(): void {$r=self::dispatch(wp_unslash($_POST));if(is_wp_error($r)){wp_send_json_error(['message'=>$r->get_error_message()],$r->get_error_code()==='forbidden'?403:400);}wp_send_json_success($r);}
 public static function assets(string $hook): void {
  if(!current_user_can('manage_woocommerce')){return;}
  if ( 'toplevel_page_cro-buddy' !== $hook || 'funnels' !== ( $_GET['section'] ?? '' ) ) {
   return;
  }
  wp_enqueue_script('crobuddy-admin-funnels',CROBUDDY_URL.'assets/admin-funnels.js',[],CROBUDDY_VERSION,true);
  wp_localize_script( 'crobuddy-admin-funnels', 'crobuddyFunnels', array(
   'url' => admin_url( 'admin-ajax.php' ),
   'nonce' => wp_create_nonce( 'crobuddy_funnels' ),
   'statuses' => self::statuses(),
   'recordFormat' => self::record_format(),
   'ctaLabels' => Funnels::cta_labels(),
   'stepError' => __( 'Enter a funnel name and select a landing page and product before continuing.', 'cro-buddy' ),
   'searching' => __( 'Searching…', 'cro-buddy' ),
   'noResults' => __( 'No eligible results. Try a different search.', 'cro-buddy' ),
   'copied' => __( 'Shortcode copied.', 'cro-buddy' ),
   'copyHelp' => __( 'Shortcode selected. Copy it using your browser or keyboard.', 'cro-buddy' ),
   /* translators: %s: saved funnel name. */
   'editHeading' => __( 'Editing %s', 'cro-buddy' ),
   'newHeading' => __( 'Configure your funnel', 'cro-buddy' ),
   'saveChanges' => __( 'Save funnel changes', 'cro-buddy' ),
   'saveNew' => __( 'Save funnel', 'cro-buddy' ),
   'editLabel' => __( 'Edit funnel', 'cro-buddy' ),
  ) );
 }
 private static function statuses(): array {
  return array( 'draft' => __( 'Draft', 'cro-buddy' ), 'published' => __( 'Published', 'cro-buddy' ), 'paused' => __( 'Paused', 'cro-buddy' ) );
 }
 private static function record_meta( array $definition ): string {
  return sprintf( self::record_format(), self::statuses()[ $definition['status'] ] ?? '', $definition['revision'] );
 }
 private static function record_format(): string {
  /* translators: 1: funnel status, 2: revision number. */
  return __( '%1$s · Revision %2$d', 'cro-buddy' );
 }
 public static function render(): void {
  if(!current_user_can('manage_woocommerce')){return;}
  crobuddy_render_legacy_funnel_conflicts();
  ?>
  <section class="crobuddy-settings-card crobuddy-funnel-library" aria-labelledby="crobuddy-saved-funnels">
   <div class="crobuddy-panel-header">
    <div>
     <h2 id="crobuddy-saved-funnels"><?php esc_html_e( 'Saved funnels', 'cro-buddy' ); ?></h2>
     <p><?php esc_html_e( 'Open a saved funnel to edit its name, products, offer discounts, button text, or caption.', 'cro-buddy' ); ?></p>
    </div>
    <button type="button" class="button" data-funnel-new><?php esc_html_e( 'New funnel', 'cro-buddy' ); ?></button>
   </div>
   <ul class="crobuddy-funnel-list" data-funnel-list>
    <?php foreach ( Funnels::definitions() as $f ) : ?>
     <li><button class="button crobuddy-funnel-record" type="button" aria-pressed="false" data-funnel-edit="<?php echo esc_attr( wp_json_encode( $f ) ); ?>" data-funnel-landing="<?php echo esc_url( get_permalink( $f['landing_id'] ) ); ?>">
      <strong><?php echo esc_html( $f['name'] ); ?></strong>
      <span><?php echo esc_html( self::record_meta( $f ) ); ?></span>
      <span class="crobuddy-funnel-edit-label"><?php esc_html_e( 'Edit funnel', 'cro-buddy' ); ?></span>
     </button></li>
    <?php endforeach; ?>
   </ul>
   <p class="crobuddy-funnel-empty"><?php esc_html_e( 'No funnels yet. Start with a landing page and a product.', 'cro-buddy' ); ?></p>
  </section>
  <div class="crobuddy-editor-layout crobuddy-has-preview">
   <form data-funnel-config class="crobuddy-settings-card crobuddy-funnel-builder" aria-labelledby="crobuddy-funnel-editor">
    <div class="crobuddy-panel-header">
     <div>
      <h2 id="crobuddy-funnel-editor"><?php esc_html_e( 'Configure your funnel', 'cro-buddy' ); ?></h2>
      <p><?php esc_html_e( 'Select a published landing page and a product or variation. Add an upsell or downsell if it suits this journey.', 'cro-buddy' ); ?></p>
     </div>
    </div>
    <input type="hidden" name="id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
    <input type="hidden" name="revision" value="0">
    <ol class="crobuddy-funnel-progress" aria-label="<?php esc_attr_e( 'Funnel setup progress', 'cro-buddy' ); ?>">
     <li data-funnel-progress="path" aria-current="step"><?php esc_html_e( '1. Shopping path', 'cro-buddy' ); ?></li>
     <li data-funnel-progress="cta"><?php esc_html_e( '2. Call to action', 'cro-buddy' ); ?></li>
    </ol>
    <div class="crobuddy-funnel-fields" data-funnel-stage="path">
     <label class="crobuddy-funnel-field"><?php esc_html_e( 'Funnel name', 'cro-buddy' ); ?><input name="name" maxlength="120" required class="regular-text"></label>
     <p class="description"><?php esc_html_e( 'Offer discounts apply to the current product price, including any sale price. Leave blank for the catalog price.', 'cro-buddy' ); ?></p>
     <?php foreach ( array(
      'landing_id' => __( 'Landing page', 'cro-buddy' ),
      'product_id' => __( 'Product or variation', 'cro-buddy' ),
      'upsell_product_id' => __( 'Optional upsell', 'cro-buddy' ),
      'downsell_product_id' => __( 'Optional downsell', 'cro-buddy' ),
     ) as $kind => $label ) : ?>
      <div class="crobuddy-funnel-product-row">
      <div class="crobuddy-funnel-picker" data-funnel-picker="<?php echo esc_attr( $kind ); ?>">
       <label class="crobuddy-funnel-field"><?php echo esc_html( $label ); ?>
        <input type="search" placeholder="<?php echo esc_attr( 'product_id' === $kind ? __( 'Product title or variation ID', 'cro-buddy' ) : __( 'Search by title (2+ characters)', 'cro-buddy' ) ); ?>" autocomplete="off" aria-controls="crobuddy-search-<?php echo esc_attr( $kind ); ?>">
       </label>
       <input type="hidden" name="<?php echo esc_attr( $kind ); ?>" value="0">
       <p data-selection></p>
       <div id="crobuddy-search-<?php echo esc_attr( $kind ); ?>" data-results aria-live="polite"></div>
      </div>
      <?php if ( in_array( $kind, array( 'upsell_product_id', 'downsell_product_id' ), true ) ) : ?>
       <label class="crobuddy-funnel-field">
        <?php echo esc_html( 'upsell_product_id' === $kind ? __( 'Upsell discount (%)', 'cro-buddy' ) : __( 'Downsell discount (%)', 'cro-buddy' ) ); ?>
        <input name="<?php echo esc_attr( 'upsell_product_id' === $kind ? 'upsell_discount' : 'downsell_discount' ); ?>" type="number" min="0" max="100" step="1" placeholder="0">
       </label>
      <?php endif; ?>
      </div>
     <?php endforeach; ?>
     <div class="crobuddy-funnel-options">
      <label class="crobuddy-funnel-field"><?php esc_html_e( 'Quantity', 'cro-buddy' ); ?><input name="quantity" type="number" min="1" max="10" value="1" required></label>
      <label class="crobuddy-funnel-field"><?php esc_html_e( 'Status', 'cro-buddy' ); ?>
       <select name="status">
        <option value="draft"><?php esc_html_e( 'Draft', 'cro-buddy' ); ?></option>
        <option value="published"><?php esc_html_e( 'Published', 'cro-buddy' ); ?></option>
        <option value="paused"><?php esc_html_e( 'Paused', 'cro-buddy' ); ?></option>
       </select>
      </label>
     </div>
    </div>
    <div class="crobuddy-funnel-fields" data-funnel-stage="cta" hidden>
     <h3 tabindex="-1" data-funnel-cta-heading><?php esc_html_e( 'Landing page call to action', 'cro-buddy' ); ?></h3>
     <p class="description"><?php esc_html_e( 'Set the button and caption for the landing page. The preview shows your copy. Your active theme styles the published button.', 'cro-buddy' ); ?></p>
     <label class="crobuddy-funnel-field"><?php esc_html_e( 'Button text', 'cro-buddy' ); ?>
      <select name="cta_preset">
       <?php foreach ( Funnels::cta_labels() as $preset => $label ) : ?>
        <option value="<?php echo esc_attr( $preset ); ?>"><?php echo esc_html( $label ); ?></option>
       <?php endforeach; ?>
       <option value="custom"><?php esc_html_e( 'Write my own', 'cro-buddy' ); ?></option>
      </select>
     </label>
     <label class="crobuddy-funnel-field" data-funnel-custom-label hidden><?php esc_html_e( 'Custom button text', 'cro-buddy' ); ?>
      <input name="cta_label" maxlength="60">
     </label>
     <label class="crobuddy-funnel-field"><?php esc_html_e( 'Caption below the button (optional)', 'cro-buddy' ); ?>
      <input name="cta_caption" maxlength="240" value="<?php echo esc_attr( Funnels::default_caption() ); ?>">
     </label>
     <div class="crobuddy-funnel-cta-sample">
      <span class="button button-primary" data-funnel-cta-label><?php esc_html_e( 'Continue to checkout', 'cro-buddy' ); ?></span>
      <p data-funnel-cta-caption></p>
     </div>
    </div>
    <div class="crobuddy-panel-actions">
     <button class="button button-primary" type="button" data-funnel-next><?php esc_html_e( 'Continue to call to action', 'cro-buddy' ); ?></button>
     <button class="button" type="button" data-funnel-back hidden><?php esc_html_e( 'Back', 'cro-buddy' ); ?></button>
     <button class="button button-primary" type="submit" hidden><?php esc_html_e( 'Save funnel', 'cro-buddy' ); ?></button>
     <p role="status" data-funnel-feedback aria-live="polite"></p>
    </div>
    <section data-funnel-generated hidden>
     <h3><?php esc_html_e( 'Landing page shortcode', 'cro-buddy' ); ?></h3>
     <p><?php esc_html_e( 'Paste this into a Shortcode block on the selected landing page. Saving offer changes updates the funnel behind this same shortcode.', 'cro-buddy' ); ?></p>
     <label class="screen-reader-text" for="crobuddy-funnel-shortcode"><?php esc_html_e( 'Landing page shortcode', 'cro-buddy' ); ?></label>
     <input id="crobuddy-funnel-shortcode" data-funnel-shortcode type="text" readonly>
     <div class="crobuddy-panel-actions">
      <button class="button" type="button" data-funnel-copy><?php esc_html_e( 'Copy shortcode', 'cro-buddy' ); ?></button>
      <a data-funnel-landing-link target="_blank" rel="noopener" hidden><?php esc_html_e( 'Open landing page', 'cro-buddy' ); ?></a>
      <span role="status" data-funnel-copy-status></span>
     </div>
    </section>
   </form>
  <section class="crobuddy-settings-card crobuddy-funnel-studio" data-funnel-preview>
   <h3><?php esc_html_e( 'Shopper preview', 'cro-buddy' ); ?></h3>
   <p><?php esc_html_e( 'Try the current selections. The preview leaves your store and orders alone.', 'cro-buddy' ); ?></p>
   <ol>
    <li><?php esc_html_e( 'Landing page', 'cro-buddy' ); ?> <strong data-funnel-preview-value="landing_id"></strong></li>
    <li><?php esc_html_e( 'Product', 'cro-buddy' ); ?> <strong data-funnel-preview-value="product_id"></strong></li>
    <li><?php esc_html_e( 'Upsell', 'cro-buddy' ); ?> <strong data-funnel-preview-value="upsell_product_id"></strong></li>
    <li><?php esc_html_e( 'Downsell after a decline', 'cro-buddy' ); ?> <strong data-funnel-preview-value="downsell_product_id"></strong></li>
    <li><?php esc_html_e( 'WooCommerce checkout', 'cro-buddy' ); ?></li>
   </ol>
   <div aria-live="polite">
    <p data-funnel-preview-step="landing"><?php esc_html_e( 'Start on the selected landing page.', 'cro-buddy' ); ?></p>
    <p data-funnel-preview-step="upsell" hidden><?php esc_html_e( 'The shopper sees the upgrade before checkout.', 'cro-buddy' ); ?></p>
    <p data-funnel-preview-step="downsell" hidden><?php esc_html_e( 'The shopper sees the alternative after declining the upgrade.', 'cro-buddy' ); ?></p>
    <p data-funnel-preview-step="checkout" hidden><?php esc_html_e( 'Checkout keeps the base product and any accepted offer.', 'cro-buddy' ); ?> <strong data-funnel-preview-basket></strong></p>
   </div>
   <div class="crobuddy-panel-actions">
   <button type="button" class="button button-primary" data-funnel-preview-action="start"><?php esc_html_e( 'Try shopper path', 'cro-buddy' ); ?></button>
   <button type="button" class="button button-primary" data-funnel-preview-action="accept" hidden><?php esc_html_e( 'Accept offer', 'cro-buddy' ); ?></button>
   <button type="button" class="button" data-funnel-preview-action="decline" hidden><?php esc_html_e( 'No thanks', 'cro-buddy' ); ?></button>
   <button type="button" class="button" data-funnel-preview-action="restart" hidden><?php esc_html_e( 'Restart preview', 'cro-buddy' ); ?></button>
   </div>
  </section></div>
  <section class="crobuddy-settings-card"><p><?php esc_html_e('Insert the generated shortcode on the selected page, then try it with a test basket. Existing cart items stay in the basket. Shoppers see only the CRO Buddy offers you choose here. Leave both offers empty to go straight to checkout.','cro-buddy'); ?></p></section><?php
 }
}
