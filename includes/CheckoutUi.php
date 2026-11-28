<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/**
 * Native checkout UI adapters. Presentational filters apply only to the
 * document render; the native registration policy and payment guards still
 * run on actual checkout, Store API and OTP requests.
 */
final class CheckoutUi
{
    private static bool $classicAnchored=false;
    private static bool $blockAnchored=false;
    private const BLOCK='ach-wp-accounts/checkout-verification';
    public static function hooks(): void
    {
        add_action('template_redirect',[self::class,'prepare'],2);
        add_action('woocommerce_checkout_after_order_review',[self::class,'classic']);
        add_filter('woocommerce_form_field',[self::class,'classicPhone'],10,3);
        add_action('init',[self::class,'registerBlock']);
        add_action('woocommerce_blocks_enqueue_checkout_block_scripts_before',[self::class,'blockAssets']);
        add_filter('render_block_woocommerce/checkout-billing-address-block',[self::class,'blockAnchor']);
        add_filter('render_block_woocommerce/checkout-actions-block',[self::class,'blockFallbackAnchor']);
        add_action('woocommerce_pay_order_after_submit',[self::class,'orderPay']);
        add_filter('render_block_woocommerce/checkout',[self::class,'blocks']);
    }

    public static function prepare(): void
    {
        if (!Frontend::checkoutSurface() || is_checkout_pay_page() ||
            ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { return; }
        // The native checkout form must remain accessible to guests, even
        // when guest payment is disabled. Auth at payment is still mandatory.
        add_filter('woocommerce_checkout_registration_required','__return_false',PHP_INT_MAX);
        add_filter('woocommerce_checkout_registration_enabled','__return_false',PHP_INT_MAX);
        remove_action('woocommerce_before_checkout_form','woocommerce_checkout_login_form',10);
    }

    public static function html(string $kind): string
    {
        return Frontend::render('checkout','checkout',Frontend::currentUrl(),
            AuthPage::secondaryUrl(Frontend::currentUrl()),$kind);
    }

    /** Native Classic field rendering, never a second billing input. */
    public static function classicPhone(string $field,string $key,array $args): string
    {
        if ($key!=='billing_phone' || self::$classicAnchored || !doing_action('woocommerce_checkout_billing') ||
            !Frontend::checkoutSurface() || is_checkout_pay_page() || ($args['type']??'')==='hidden') { return $field; }
        self::$classicAnchored=true;
        return $field.self::html('classic');
    }

    public static function classic(): void
    {
        if (!self::$classicAnchored && Frontend::checkoutSurface()) { echo self::html('classic'); }
    }

    public static function orderPay(): void
    {
        if (CheckoutGate::enabled() && is_checkout_pay_page() && !is_order_received_page()) {
            echo self::html('order-pay');
        }
    }

    /** A registered checkout-fields sibling: no edits to saved merchant blocks. */
    public static function registerBlock(): void
    {
        if (!defined('WC_VERSION')) { return; }
        register_block_type(self::BLOCK,[
            'api_version'=>3,
            'title'=>__('Mobile verification','ach-wp-accounts'),
            'parent'=>['woocommerce/checkout-fields-block'],
            'supports'=>['inserter'=>false,'html'=>false,'multiple'=>false],
            'render_callback'=>static fn()=>'<div data-block-name="'.esc_attr(self::BLOCK).'" class="wp-block-ach-wp-accounts-checkout-verification"></div>',
        ]);
    }

    public static function blockAssets(): void
    {
        if (!Frontend::checkoutSurface() || is_checkout_pay_page() ||
            !wp_script_is('wc-blocks-checkout','registered')) { return; }
        wp_enqueue_script('ach-wpa-checkout-block',plugin_dir_url(dirname(__DIR__).'/ach-wp-accounts.php').'assets/checkout-block.js',
            ['wc-blocks-checkout','wp-element'],(string)filemtime(dirname(__DIR__).'/assets/checkout-block.js'),true);
    }

    private static function anchorBlock(): string
    {
        if (self::$blockAnchored || !Frontend::checkoutSurface() || is_checkout_pay_page() ||
            !wp_script_is('wc-blocks-checkout','registered')) { return ''; }
        self::$blockAnchored=true;
        return render_block(['blockName'=>self::BLOCK,'attrs'=>[],'innerBlocks'=>[],'innerHTML'=>'','innerContent'=>[]]);
    }

    public static function blockAnchor(string $content): string
    {
        return $content.self::anchorBlock();
    }

    public static function blockFallbackAnchor(string $content): string
    {
        return self::anchorBlock().$content;
    }

    public static function blocks(string $content): string
    {
        if (!Frontend::checkoutSurface() || is_checkout_pay_page()) { return $content; }
        // Supported validation observer is registered by WooCommerce. Retain
        // the original block markup, including any gateway extensions.
        if (wp_script_is('wc-blocks-checkout-events','registered')) {
            wp_enqueue_script('wc-blocks-checkout-events');
            wp_enqueue_script('wc-blocks-data');
        }
        // The one plugin-owned controller survives React remounts. The
        // registered sibling hosts it when supported; older/custom templates
        // keep the original compact, server-enforced fallback.
        return $content.'<div data-ach-blocks-root>'.self::html('blocks').'</div>';
    }
}
