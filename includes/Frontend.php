<?php
// Scope verification only.
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** One presentation adapter for native login, account, checkout and shortcodes. */
final class Frontend
{
    public static function hooks(): void
    {
        add_action('init', [self::class, 'register']);
        add_action('wp_enqueue_scripts', [self::class, 'pageAssets']);
        add_action('admin_enqueue_scripts', static function (string $hook): void {
            if ($hook === 'profile.php' && BrowserApi::enabled()) {
                self::assets();
            }
        });
        add_action('admin_footer-profile.php', [self::class, 'profile']);
        add_action('template_redirect', [self::class, 'protectCheckout'], 0);
        add_action('woocommerce_before_edit_account_form', [self::class, 'profile']);
    }

    public static function register(): void
    {
        add_shortcode('ach_wp_accounts', [self::class, 'shortcode']);
        load_plugin_textdomain('ach-wp-accounts', false, 'ach-wp-accounts/languages');
        $base = plugin_dir_url(dirname(__DIR__) . '/ach-wp-accounts.php');
        wp_register_style('ach-wp-accounts', $base . 'assets/accounts.css', [], (string) filemtime(dirname(__DIR__) . '/assets/accounts.css'));
        wp_register_script('ach-wp-accounts', $base . 'assets/accounts.js', [], (string) filemtime(dirname(__DIR__) . '/assets/accounts.js'), true);
    }

    public static function assets(): void
    {
        wp_enqueue_style('ach-wp-accounts');
        wp_enqueue_script('ach-wp-accounts');
        Appearance::assets();
    }

    public static function defaultRedirect(): string
    {
        return function_exists('wc_get_page_id') && wc_get_page_id('myaccount') > 0
            ? wc_get_page_permalink('myaccount') : home_url('/');
    }

    /** Accept same-origin absolute URLs or local absolute paths, never external destinations. */
    public static function localUrl(string $url, string $fallback = ''): string
    {
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || !isset($home['scheme'], $home['host'])) {
            return $fallback;
        }
        $origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $url = $origin . $url;
        }
        $safe = wp_validate_redirect($url, '');
        if ($safe === '') {
            return $fallback;
        }
        $parts = wp_parse_url($safe);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) ||
            strcasecmp($parts['scheme'] ?? '', $home['scheme']) !== 0 ||
            strcasecmp($parts['host'] ?? '', $home['host']) !== 0 ||
            (int) ($parts['port'] ?? ($home['scheme'] === 'https' ? 443 : 80)) !==
                (int) ($home['port'] ?? ($home['scheme'] === 'https' ? 443 : 80))) {
            return $fallback;
        }
        return $safe;
    }

    public static function currentUrl(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        return self::localUrl(is_string($uri) ? wp_unslash($uri) : '', self::defaultRedirect());
    }

    public static function pageAssets(): void
    {
        if (!BrowserApi::enabled() && !CheckoutGate::enabled()) {
            return;
        }
        $post = get_post();
        $relevant = (function_exists('is_account_page') && is_account_page()) ||
            (function_exists('is_checkout') && is_checkout()) ||
            ($post instanceof \WP_Post && has_shortcode($post->post_content, 'ach_wp_accounts'));
        if ($relevant) {
            self::assets();
        }
    }

    private static function nativeAccountUrl(string $return): string
    {
        return AuthPage::secondaryUrl($return);
    }

    public static function profile(): void
    {
        if (BrowserApi::enabled() && is_user_logged_in()) {
            echo self::render('account', 'profile', self::currentUrl(), '');
        }
    }

    /** [ach_wp_accounts] or [ach_wp_accounts display="popup"], registration follows site policy. */
    public static function shortcode(mixed $attrs = []): string
    {
        if (!BrowserApi::enabled()) {
            return '';
        }
        $attrs = shortcode_atts(['display' => 'inline'], is_array($attrs) ? $attrs : [], 'ach_wp_accounts');
        $context = function_exists('wc_get_page_id') && wc_get_page_id('myaccount') > 0 ? 'account' : 'wp';
        $return = self::currentUrl();
        $form = self::render($context, 'login', $return, self::nativeAccountUrl($return));
        if ($attrs['display'] !== 'popup') {
            return '<div data-ach-embedded>'.$form.'</div>';
        }
        return '<div class="ach-accounts-popup"><button type="button" class="button" data-ach-popup-open>' .
            esc_html__('Sign in', 'ach-wp-accounts') . '</button><dialog class="ach-accounts-dialog" aria-label="' .
            esc_attr__('Sign in', 'ach-wp-accounts') . '"><button type="button" class="ach-accounts-link" data-ach-popup-close>' .
            esc_html__('Close', 'ach-wp-accounts') . '</button><div data-ach-embedded>' . $form . '</div></dialog></div>';
    }

    public static function checkoutSurface(): bool
    {
        global $wp;
        if (isset($wp->query_vars['order-received'])) {
            return false;
        }
        if (!CheckoutGate::enabled() || !function_exists('is_checkout') || is_admin() ||
            (defined('REST_REQUEST') && REST_REQUEST) || !is_checkout() || is_order_received_page()) {
            return false;
        }
        // Preserve Woo's old receipt URLs; actual payment attempts remain
        // guarded at the server boundary even on a legacy pay link.
        if (isset($_GET['order'], $_GET['key']) && !is_checkout_pay_page()) {
            return false;
        }
        return is_checkout_pay_page() || (WC()->cart && !WC()->cart->is_empty());
    }

    public static function protectCheckout(): void
    {
        if (self::checkoutSurface()) {
            // Qualified and unqualified HTML differ. Do not allow a shared
            // page cache to store either version or an order key.
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
            if (!headers_sent()) {
                header('Referrer-Policy: no-referrer', true);
            }
        }
    }

    /** Static form shell: no account identity, nonce, OTP or proof in cacheable HTML. */
    public static function render(string $context, string $surface, string $return, string $native, string $checkoutKind = '', string $initialPurpose = 'login'): string
    {
        self::assets();
        $enabled = BrowserApi::enabled();
        $cap = Capabilities::forContext($context);
        $initial = $surface==='login' && $enabled;
        $reset = $initialPurpose==='password_reset';
        $authContext = $context==='wp'?'wp':'account';
        $strings = [
            'login' => __('Sign in', 'ach-wp-accounts'),
            'register' => __('Sign in or register', 'ach-wp-accounts'),
            'phone' => __('Enter your mobile number.', 'ach-wp-accounts'),
            'link' => __('Verify a mobile number for your current account.', 'ach-wp-accounts'),
            'step' => __('Verify your registered mobile number.', 'ach-wp-accounts'),
            'change' => __('Change your mobile number.', 'ach-wp-accounts'),
            'verified' => __('Your mobile number is verified.', 'ach-wp-accounts'),
            'signed_in' => __('You are signed in.', 'ach-wp-accounts'),
            'sent' => __('Enter the code sent to your mobile number.', 'ach-wp-accounts'),
            'uncertain' => __('The message may have been sent. Enter the code if you receive it.', 'ach-wp-accounts'),
            'failed' => __('The code could not be sent. Please try again.', 'ach-wp-accounts'),
            'network' => __('Could not reach the verification service. Please try again.', 'ach-wp-accounts'),
            'start_uncertain' => __('The request result is uncertain. Enter your credentials again if needed and start again.', 'ach-wp-accounts'),
            'completion_uncertain' => __('The verification result could not be confirmed. Review your account or return to checkout before trying again.', 'ach-wp-accounts'),
            'review_status' => __('Review account status', 'ach-wp-accounts'),
            'email_uncertain' => __('Delivery could not be confirmed. Check your inbox and review your account before requesting another link.', 'ach-wp-accounts'),
            'password_enrollment_uncertain' => __('The password change could not be confirmed. Try signing in with the new password or review your account before trying again.', 'ach-wp-accounts'),
            'issue_uncertain' => __('The request result is uncertain. Retry the same request before requesting a new code.', 'ach-wp-accounts'),
            'unavailable' => __('Mobile verification is temporarily unavailable.', 'ach-wp-accounts'),
            'retry' => __('Retry request', 'ach-wp-accounts'),
            'send' => __('Get verification code', 'ach-wp-accounts'),
            'challenge_required'=>__('Complete the security check before requesting a code.','ach-wp-accounts'),
            'challenge_work'=>__('Checking your browser…','ach-wp-accounts'),
            'manual_delivery_failed'=>__('SMS could not be sent. If support provides a verification code, enter it here, or request another message.','ach-wp-accounts'),
            'challenge_expired'=>__('Security check expired. Please start again.','ach-wp-accounts'),
            'challenge_wrong_answer'=>__('The answer is incorrect. Please try again.','ach-wp-accounts'),
            'challenge_answer_required'=>__('Enter the answer to the security question.','ach-wp-accounts'),
            'challenge_complete'=>__('Security check complete. Request your code.','ach-wp-accounts'),
            'challenge_unavailable'=>__('Security check is temporarily unavailable. Try again or use another available sign-in method.','ach-wp-accounts'),
            'continue' => __('Verify and continue', 'ach-wp-accounts'),
            'resend' => __('Send a new code', 'ach-wp-accounts'),
            'expired' => __('The code has expired. Request a new one.', 'ach-wp-accounts'),
            'success' => __('Verified. Continuing…', 'ach-wp-accounts'),
            'password' => __('Current password', 'ach-wp-accounts'),
            'native_session_required' => __('Your account session could not be confirmed. Sign in again before continuing to payment.', 'ach-wp-accounts'),
            'link_password_description' => __('Confirm your current password to authorize linking the mobile number, then verify the number.', 'ach-wp-accounts'),
            'password_change' => __('Use your current password to change the number', 'ach-wp-accounts'),
            'change_mobile' => __('Change mobile number', 'ach-wp-accounts'),
            'edit' => __('Edit number', 'ach-wp-accounts'),
            'retry_status' => __('Try again', 'ach-wp-accounts'),
            'email_requested' => __('Check your email for the confirmation link. Your account email has not changed yet.', 'ach-wp-accounts'),
            'email_confirmed' => __('This email is already confirmed.', 'ach-wp-accounts'),
            'password_saved' => __('Your password was saved.', 'ach-wp-accounts'),
            'password_mismatch' => __('Passwords do not match.', 'ach-wp-accounts'),
            'manage_email' => __('Use the optional recovery options to add or change your email.', 'ach-wp-accounts'),
            'continue_checkout' => __('Continue checkout', 'ach-wp-accounts'),
            'verify_pay' => __('Verify and continue to payment', 'ach-wp-accounts'),
            'checkout_confirmed' => __('Mobile verified. Review your order and select Pay to continue.', 'ach-wp-accounts'),
            'checkout_changed' => __('Your checkout has changed. Review your order and select Pay again.', 'ach-wp-accounts'),
            'checkout_mismatch' => __('Use the mobile number linked to your account, or manage your account mobile number first.', 'ach-wp-accounts'),
            'checkout_phone_uneditable' => __('The checkout mobile number cannot be used or changed here. Update it using the checkout address controls or contact support before paying.', 'ach-wp-accounts'),
            'close' => __('Close', 'ach-wp-accounts'),
            'checkout_mobile_required' => __('Enter a valid mobile number before payment.', 'ach-wp-accounts'),
            'checkout_refresh_failed' => __('Mobile verified, but checkout could not be refreshed. Select Pay to try again.', 'ach-wp-accounts'),
            'cancel_verification' => __('Cancel verification', 'ach-wp-accounts'),
            'checking' => __('Checking…', 'ach-wp-accounts'),
            'recover' => __('Link mobile to an existing account', 'ach-wp-accounts'),
            'recover_title' => __('Link an existing account', 'ach-wp-accounts'),
            'reset_title' => __('Reset password by mobile', 'ach-wp-accounts'),
            'reset_phone' => __('Enter the mobile number already verified on your account.', 'ach-wp-accounts'),
            'reset_code' => __('Verify recovery code', 'ach-wp-accounts'),
            'new_password' => __('Set a new password', 'ach-wp-accounts'),
            'reset_uncertain' => __('The password change result is uncertain. Try signing in with the new password or restart recovery.', 'ach-wp-accounts'),
            'reset_done' => __('Your password was reset.', 'ach-wp-accounts'),
            'profile_required' => __('Complete your account details', 'ach-wp-accounts'),
            'profile_saved' => __('Mobile number verified.', 'ach-wp-accounts'),
            'success_title' => __('Verification successful', 'ach-wp-accounts'),
            'sign_in_success' => __('Sign-in successful.', 'ach-wp-accounts'),
            'success_continue' => __('Continue', 'ach-wp-accounts'),
            'sign_in_again' => __('Sign in again', 'ach-wp-accounts'),
            'success_profile' => __('Return to account details', 'ach-wp-accounts'),
            'unverified' => __('Your mobile number is not verified.', 'ach-wp-accounts'),
            'no_mobile' => __('No mobile number is linked to your account.', 'ach-wp-accounts'),
            'verify_mobile' => __('Verify mobile number', 'ach-wp-accounts'),
            'add_mobile' => __('Add mobile number', 'ach-wp-accounts'),
            'cancel' => __('Cancel', 'ach-wp-accounts'),
            'changed_billing' => __('The order mobile was updated. Review the order and select Pay again.', 'ach-wp-accounts'),
            'method_disabled' => __('This account method is unavailable.', 'ach-wp-accounts'),
            'recover_description' => __('Confirm your existing account credentials and verify a mobile number to keep your account.', 'ach-wp-accounts'),
            'return_mobile' => __('Continue with mobile number', 'ach-wp-accounts'),
            'required' => __('Complete the required field.', 'ach-wp-accounts'),
        ];
        $id = wp_unique_id('ach-accounts-');
        $title = $surface === 'checkout' ? __('Verify your mobile to continue checkout', 'ach-wp-accounts')
            : ($surface === 'profile' ? __('Mobile number', 'ach-wp-accounts') :
                ($reset ? $strings['reset_title'] : ($cap['mobile_registration'] ? $strings['register'] : $strings['login'])));
        $nativeLabel = NativeAccess::passwordAllowed() ? __('Sign in with password', 'ach-wp-accounts') : __('Register with email', 'ach-wp-accounts');
        ob_start();
        ?>
        <section class="ach-accounts<?php echo $checkoutKind !== '' ? ' ach-checkout-verification' : ''; ?>" data-ach-accounts<?php if ($checkoutKind !== ''): ?> data-checkout-kind="<?php echo esc_attr($checkoutKind); ?>" hidden<?php endif; ?> data-context="<?php echo esc_attr($context); ?>" data-login-url="<?php echo esc_url(AuthPage::url(AuthPage::commerceAvailable()?'account':'wp',$return)); ?>"
            data-surface="<?php echo esc_attr($surface); ?>" data-initial-purpose="<?php echo esc_attr($initialPurpose); ?>" data-capabilities="<?php echo esc_attr(wp_json_encode($cap)); ?>" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php', 'https')); ?>"
            data-return="<?php echo esc_url(self::localUrl($return, self::defaultRedirect())); ?>"
            data-enabled="<?php echo $enabled ? '1' : '0'; ?>"
            data-strings="<?php echo esc_attr(wp_json_encode($strings)); ?>" aria-labelledby="<?php echo esc_attr($id . '-title'); ?>">
            <h2 id="<?php echo esc_attr($id . '-title'); ?>" data-ach-title><?php echo esc_html($title); ?></h2>
            <p data-ach-description aria-live="polite"><?php echo esc_html($surface === 'checkout' ? CheckoutGate::message() : ($reset ? $strings['reset_phone'] : ($surface==='profile' ? $strings['checking'] : $strings['phone']))); ?></p>
            <?php if ($surface==='profile'): ?><div class="ach-profile-identity"><?php endif; ?>
            <p data-ach-current hidden><span data-ach-identity-icon aria-hidden="true"></span> <bdi dir="ltr"></bdi></p>
            <?php if ($surface==='profile'): ?>
                <button type="button" class="ach-accounts-secondary" data-ach-verify-profile hidden><?php echo esc_html($strings['verify_mobile']); ?></button>
                <button type="button" class="ach-accounts-secondary" data-ach-change hidden><?php echo esc_html($strings['change_mobile']); ?></button>
            </div>
            <?php endif; ?>
            <p data-ach-status role="status" aria-live="polite"></p>
            <div data-ach-success hidden role="status" aria-live="polite" tabindex="-1">
                <span class="ach-success-mark" aria-hidden="true">✓</span>
                <strong data-ach-success-title><?php echo esc_html($strings['success_title']); ?></strong>
                <p data-ach-success-message></p>
                <div class="wp-block-button ach-primary-wrap"><a data-ach-success-continue class="wp-block-button__link wp-element-button ach-accounts-primary" hidden href="<?php echo esc_url(self::localUrl($return,self::defaultRedirect())); ?>"><?php echo esc_html($strings['success_continue']); ?></a></div>
                <?php if ($surface==='profile'): ?><button type="button" class="ach-accounts-secondary" data-ach-success-profile><?php echo esc_html($strings['success_profile']); ?></button><?php endif; ?>
            </div>
            <?php if (!$enabled): ?>
                <p><?php echo esc_html($strings['unavailable']); ?></p>
            <?php endif; ?>
            <?php if ($checkoutKind !== ''): ?><div data-ach-form hidden><?php else: ?><form method="post" data-ach-form<?php if (!$initial): ?> hidden<?php endif; ?>><?php endif; ?>
                <div data-ach-mobile-field>
                    <?php echo FormField::render($id.'-mobile',__('Mobile number','ach-wp-accounts'),['type'=>'tel','inputmode'=>'tel','autocomplete'=>'tel','data-ach-mobile'=>true],'mobile'); ?>
                </div>
                <div data-ach-login-field hidden>
                    <?php echo FormField::render($id.'-login',Settings::flag('allow_email_login')?__('Email or username','ach-wp-accounts'):__('Username','ach-wp-accounts'),['type'=>'text','autocomplete'=>'username','data-ach-login'=>true,'disabled'=>true],'identifier'); ?>
                </div>
                <div data-ach-password-field hidden>
                    <?php echo FormField::render($id.'-password',$strings['password'],['type'=>'password','autocomplete'=>'current-password','data-ach-password'=>true,'disabled'=>true],'password',true); ?>
                </div>
                <div data-ach-code-field hidden>
                    <?php echo FormField::render($id.'-code',__('Verification code','ach-wp-accounts'),['type'=>'text','inputmode'=>'numeric','autocomplete'=>'one-time-code','maxlength'=>6,'data-ach-code'=>true,'disabled'=>true],'code'); ?>
                </div>
                <div data-ach-profile-fields hidden>
                    <?php foreach (['first_name'=>__('First name','ach-wp-accounts'),'last_name'=>__('Last name','ach-wp-accounts')] as $field=>$label): ?>
                        <div data-ach-name-field="<?php echo esc_attr($field); ?>" hidden>
                            <?php echo FormField::render($id.'-'.$field,$label,['type'=>'text','autocomplete'=>$field==='first_name'?'given-name':'family-name','data-ach-name'=>$field,'disabled'=>true],'name'); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div data-ach-reset-fields hidden>
                    <?php echo FormField::render($id.'-reset-new',__('New password','ach-wp-accounts'),['type'=>'password','autocomplete'=>'new-password','data-ach-reset-new'=>true,'disabled'=>true],'password',true); ?>
                    <?php echo FormField::render($id.'-reset-confirm',__('Confirm new password','ach-wp-accounts'),['type'=>'password','autocomplete'=>'new-password','data-ach-reset-confirm'=>true,'disabled'=>true],'password',true); ?>
                </div>
                <div hidden aria-hidden="true"><input type="text" data-ach-contact-reference tabindex="-1" autocomplete="off"></div>
                <div data-ach-challenge hidden style="max-width:100%"></div>
                <template data-ach-local-question>
                    <p id="<?php echo esc_attr($id.'-challenge-question'); ?>" data-ach-question-text dir="ltr"></p>
                    <?php echo FormField::render($id.'-challenge-answer',__('Answer the security question','ach-wp-accounts'),['type'=>'text','inputmode'=>'numeric','autocomplete'=>'off','aria-describedby'=>$id.'-challenge-question','data-ach-challenge-answer'=>true],'code'); ?>
                </template>
                <div class="ach-accounts-utility">
                    <bdi dir="ltr" data-ach-masked hidden></bdi>
                    <button type="button" class="ach-accounts-link" data-ach-resend hidden><?php echo esc_html($strings['resend']); ?></button>
                </div>
                <div class="wp-block-button ach-primary-wrap"><button type="<?php echo $checkoutKind !== '' ? 'button' : 'submit'; ?>" class="wp-block-button__link wp-element-button ach-accounts-primary" data-ach-submit<?php if ($initial): ?> disabled<?php endif; ?>><?php echo esc_html($strings['send']); ?></button></div>
            <?php if ($checkoutKind !== ''): ?></div><?php else: ?></form><?php endif; ?>
            <div class="ach-accounts-actions">
                <button type="button" class="ach-accounts-secondary" data-ach-edit hidden><?php echo esc_html($strings['edit']); ?></button>
                <?php if ($checkoutKind !== ''): ?><button type="button" class="ach-accounts-secondary" data-ach-cancel><?php esc_html_e('Cancel verification','ach-wp-accounts'); ?></button><?php endif; ?>
                <button type="button" class="ach-accounts-secondary" data-ach-cancel-profile hidden><?php echo esc_html($strings['cancel']); ?></button>
            </div>
            <?php if ($surface !== 'profile'): ?>
                <button type="button" class="ach-accounts-link" data-ach-recover<?php if (!$initial || !$cap['first_link'] || $reset): ?> hidden<?php endif; ?>><?php echo esc_html($strings['recover']); ?></button>
                <a class="ach-accounts-native" data-ach-reset<?php if (!$initial || (!$cap['email_reset'] && !$cap['mobile_reset']) || $reset): ?> hidden<?php endif; ?> href="<?php echo esc_url(AuthPage::url($authContext,$return,'forgot')); ?>"<?php if ($surface === 'checkout'): ?> target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php esc_html_e('Forgot password?', 'ach-wp-accounts'); ?></a>
            <?php endif; ?>
            <?php if ($surface!=='profile'): ?>
                <button type="button" class="ach-accounts-link" data-ach-verify-profile hidden><?php echo esc_html($strings['verify_mobile']); ?></button>
                <button type="button" class="ach-accounts-link" data-ach-change hidden><?php echo esc_html($strings['change_mobile']); ?></button>
            <?php endif; ?>
            <button type="button" class="ach-accounts-link" data-ach-password-change hidden><?php echo esc_html($strings['password_change']); ?></button>
            <button type="button" class="ach-accounts-link" data-ach-retry hidden><?php echo esc_html($strings['retry_status']); ?></button>
            <?php if ($native !== ''): ?>
                <a class="ach-accounts-native" data-ach-native-link href="<?php echo esc_url($native); ?>"<?php if ($surface==='checkout'): ?> target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html($nativeLabel); ?></a>
            <?php endif; ?>
            <?php if ($surface === 'checkout' && AuthPage::commerceAvailable()): ?>
                <button type="button" class="ach-accounts-link" data-ach-use-account-mobile hidden><?php esc_html_e('Use account mobile for this order','ach-wp-accounts'); ?></button>
                <a class="ach-accounts-native" data-ach-profile-link target="_blank" rel="noopener noreferrer" hidden href="<?php echo esc_url(wc_get_account_endpoint_url('edit-account')); ?>"><?php esc_html_e('Manage your mobile number', 'ach-wp-accounts'); ?></a>
            <?php endif; ?>
            <?php if ($surface === 'profile'): ?>
                <details class="ach-accounts-recovery" data-ach-recovery hidden>
                    <summary><?php esc_html_e('Optional recovery options', 'ach-wp-accounts'); ?></summary>
                    <p><?php esc_html_e('Your mobile sign-in remains available. Add an email or password only if you want another way to access your account.', 'ach-wp-accounts'); ?></p>
                    <form method="post" data-ach-recovery-email hidden>
                        <?php echo FormField::render($id.'-email',__('Recovery email','ach-wp-accounts'),['type'=>'email','autocomplete'=>'email','data-ach-email'=>true,'required'=>true],'email'); ?>
                        <div class="wp-block-button ach-primary-wrap"><button type="submit" class="wp-block-button__link wp-element-button ach-accounts-primary"><?php esc_html_e('Send confirmation link', 'ach-wp-accounts'); ?></button></div>
                    </form>
                    <form method="post" data-ach-recovery-password hidden>
                        <p><?php esc_html_e('Username for native sign-in:', 'ach-wp-accounts'); ?> <bdi data-ach-username dir="ltr"></bdi></p>
                        <?php echo FormField::render($id.'-new-password',__('New password','ach-wp-accounts'),['type'=>'password','autocomplete'=>'new-password','data-ach-new-password'=>true,'required'=>true],'password',true); ?>
                        <?php echo FormField::render($id.'-confirm-password',__('Confirm new password','ach-wp-accounts'),['type'=>'password','autocomplete'=>'new-password','data-ach-confirm-password'=>true,'required'=>true],'password',true); ?>
                        <div class="wp-block-button ach-primary-wrap"><button type="submit" class="wp-block-button__link wp-element-button ach-accounts-primary"><?php esc_html_e('Save password', 'ach-wp-accounts'); ?></button></div>
                    </form>
                    <p data-ach-recovery-status role="status" aria-live="polite"></p>
                </details>
                <button type="button" class="ach-accounts-link" data-ach-enroll hidden><?php esc_html_e('Manage recovery options','ach-wp-accounts'); ?></button>
            <?php endif; ?>
            <noscript><p><?php esc_html_e('Enable JavaScript to verify your mobile number. Native sign-in remains available where permitted.', 'ach-wp-accounts'); ?></p></noscript>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
