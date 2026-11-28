<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** Public native account-method policy, independent of the presentation adapter. */
final class NativeAccess
{
    private static bool $reauthenticating = false;
    private static int $applicationUser = 0;
    private static bool $mobileReset = false;
    // Only an identifier snapshot, not a credential or authentication grant.
    private static array|false|null $passwordAlias = null;
    // Request-local contract flags; the Store API reference points to the
    // existing native request, cleared after its callback. No password copy.
    private static ?array $customerSignup = null;
    private static ?\WP_REST_Request $storeCheckout = null;

    public static function checkingMobileReset(): bool
    {
        return self::$mobileReset;
    }

    /** Check native policy without conflating the independent email channel. */
    public static function mobileResetAllowed(\WP_User $user): bool
    {
        $previous = self::$mobileReset;
        self::$mobileReset = true;
        try { return wp_is_password_reset_allowed_for_user($user)===true; }
        finally { self::$mobileReset = $previous; }
    }

    public static function emailResetAllowed(mixed $allow, int $id): mixed
    {
        if ($allow!==true || self::$mobileReset || Settings::flag('allow_email_password_reset') ||
            AccountPolicy::accountOperator()) { return $allow; }
        $user = get_userdata($id);
        return $user instanceof \WP_User && AccountPolicy::ordinary($user) ? false : $allow;
    }

    public static function validateNativeReset(\WP_Error $errors, mixed $user): void
    {
        // Native reset keys issued before a policy change must not bypass it.
        // Plugin mobile reset/enrollment and administrative profile changes
        // are distinct, explicitly authorized operations.
        $native = did_action('login_form_rp') || did_action('login_form_resetpass') ||
            isset($_POST['wc_reset_password'],$_POST['reset_key']);
        if ($native && $user instanceof \WP_User &&
            (self::emailResetAllowed(true,$user->ID)!==true || EmailRecovery::allow(true,$user->ID)!==true)) {
            $errors->add('ach_accounts_reset_disabled',__('Password reset by email is unavailable for this account.','ach-wp-accounts'));
        }
    }

    public static function emailIdentifierAllowed(string $login, \WP_User $user): bool
    {
        if (Settings::flag('allow_email_login') || !is_email($login)) { return true; }
        // An email-shaped exact native username is still a username.
        $byLogin = get_user_by('login',$login);
        return $byLogin instanceof \WP_User && $byLogin->ID===$user->ID;
    }

    public static function hooks(): void
    {
        add_action('wp_authenticate',[self::class,'resolvePasswordAlias'],PHP_INT_MIN,1);
        add_filter('authenticate', static function ($result) {
            self::$applicationUser = 0;
            return $result;
        }, PHP_INT_MIN);
        add_action('application_password_did_authenticate', static function (\WP_User $user): void {
            self::$applicationUser = $user->ID;
        });
        add_filter('authenticate', [self::class, 'password'], PHP_INT_MAX, 3);
        add_filter('allow_password_reset',[self::class,'emailResetAllowed'],PHP_INT_MAX,2);
        add_action('validate_password_reset',[self::class,'validateNativeReset'],PHP_INT_MAX,2);
        add_filter('registration_errors', [self::class, 'registration'], PHP_INT_MAX, 3);
        add_filter('woocommerce_registration_errors', [self::class, 'customerRegistration'], PHP_INT_MAX, 3);
        add_filter('woocommerce_process_registration_errors', [self::class, 'commerceRegistration'], PHP_INT_MAX, 4);
        add_action('woocommerce_after_checkout_validation',[self::class,'classicRegistration'],PHP_INT_MAX,2);
        add_filter('rest_request_before_callbacks',[self::class,'storeRegistration'],PHP_INT_MAX,3);
        add_filter('rest_request_after_callbacks',[self::class,'clearStoreRegistration'],PHP_INT_MAX,3);
    }

    public static function passwordAllowed(): bool
    {
        return Settings::flag('allow_password_login');
    }

    public static function emailAllowed(): bool
    {
        return Settings::flag('allow_email_registration');
    }

    /**
     * Map a public password identifier before native authentication. Never
     * authenticate a password here, claim possession, or consult billing meta.
     */
    public static function resolvePasswordAlias(string &$login): void
    {
        self::$passwordAlias = null;
        if (self::$reauthenticating) { return; }
        $submitted = AuthPage::passwordIdentifierRequest();
        if ($submitted==='' || ($submitted!==trim($login) && sanitize_user($submitted)!==trim($login))) { return; }
        try { $mobile=Mobile::normalize($submitted); }
        catch (\InvalidArgumentException $error) { return; }
        try {
            $identity=Identity::byMobile($mobile);
            if (!$identity) { return; } // A native numeric username remains a username.
            $user=get_userdata((int)$identity->user_id);
            $native=get_user_by('login',sanitize_user($submitted));
            if (!$user instanceof \WP_User || !AccountPolicy::ordinary($user) ||
                ($native instanceof \WP_User && $native->ID!==$user->ID)) {
                self::$passwordAlias=false;
                return;
            }
            self::$passwordAlias=['user'=>$user->ID,'mobile'=>$mobile,'revision'=>$identity->revision,'login'=>$user->user_login];
            $login=$user->user_login;
        } catch (VerificationError $error) {
            self::$passwordAlias=false;
        }
    }

    /** Do not alter application-password, XML-RPC, CLI or existing-session authority. */
    public static function password(mixed $result, mixed $login, #[\SensitiveParameter] mixed $password): mixed
    {
        $machine = $result instanceof \WP_User && self::$applicationUser === $result->ID;
        self::$applicationUser = 0;
        $alias=self::$passwordAlias;
        self::$passwordAlias=null;
        if ($alias===false) {
            return new \WP_Error('invalid_credentials',__('Invalid credentials.','ach-wp-accounts'));
        }
        if (is_array($alias) && $result instanceof \WP_User) {
            try {
                $identity=Identity::byUser($alias['user']);
                if ($machine || $result->ID!==$alias['user'] || $login!==$alias['login'] ||
                    !AccountPolicy::ordinary($result) || !$identity ||
                    $identity->mobile!==$alias['mobile'] || $identity->revision!==$alias['revision']) {
                    throw new VerificationError('identity_changed');
                }
            } catch (VerificationError $error) {
                return new \WP_Error('invalid_credentials',__('Invalid credentials.','ach-wp-accounts'));
            }
        }
        if (self::$reauthenticating && $machine) {
            return new \WP_Error('reauthentication_required');
        }
        if ($machine || self::$reauthenticating || !is_string($password) || $password === '' ||
            !$result instanceof \WP_User || !AccountPolicy::ordinary($result) ||
            (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) ||
            (defined('WP_CLI') && WP_CLI)) {
            return $result;
        }
        if (self::passwordAllowed() && is_string($login) && self::emailIdentifierAllowed($login,$result)) {
            return $result;
        }
        return new \WP_Error('ach_accounts_password_disabled',
            __('Password sign-in is unavailable for this account. Use your verified mobile number or contact support.', 'ach-wp-accounts'));
    }

    /** This is proof of existing authenticated account authority, not a new public login. */
    public static function reauthenticate(string $login, #[\SensitiveParameter] string $password): \WP_User|\WP_Error
    {
        $previous = self::$reauthenticating;
        self::$reauthenticating = true;
        try {
            do_action_ref_array('wp_authenticate', [&$login, &$password]);
            return wp_authenticate($login, $password);
        } finally {
            self::$reauthenticating = $previous;
        }
    }

    public static function registration(mixed $errors, string $login, string $email, string $context = 'wp', ?bool $generated = null): mixed
    {
        // The shared mobile registration engine calls the native validation
        // hooks with an empty email. Core/WC themselves require a valid email
        // for native public registration, and do not use this exception.
        if ($errors instanceof \WP_Error && $email !== '' && !Capabilities::emailSignup($context,false,$generated)) {
            $errors->add('ach_accounts_email_registration_disabled',
                __('Registration with email is disabled. Register with your mobile number.', 'ach-wp-accounts'));
        }
        return $errors;
    }

    public static function customerRegistration(mixed $errors, string $login, string $email): mixed
    {
        // Native authorized provisioning is not public account signup. Never
        // infer privilege from is_admin(), which also covers anonymous AJAX.
        if (current_user_can('create_users') ||
            (defined('REST_REQUEST') && REST_REQUEST && current_user_can('manage_woocommerce'))) {
            return $errors;
        }
        $contract = self::$customerSignup;
        self::$customerSignup = null;
        if (self::$storeCheckout !== null) {
            // Read the live request at the creation boundary: native route
            // hooks may normalize its parameters after REST dispatch starts.
            $billing = self::$storeCheckout->get_param('billing_address');
            if (is_array($billing) && sanitize_email((string)($billing['email']??''))===$email) {
                return self::registration($errors,$login,$email,'checkout',empty(self::$storeCheckout->get_param('customer_password')));
            }
        }
        if ($contract !== null && $contract['email']===$email) {
            return self::registration($errors,$login,$email,$contract['context'],$contract['generated']);
        }
        // WC's shared validation hook lacks the password argument. Outside
        // known public forms do not assume a customer knows a password.
        return self::registration($errors,$login,$email,'account',true);
    }

    public static function commerceRegistration(mixed $errors, string $login, #[\SensitiveParameter] string $password, string $email): mixed
    {
        $generated = empty($password); // wc_create_new_customer uses empty().
        self::$customerSignup = null;
        $errors = self::registration($errors,$login,$email,'account',$generated);
        if ($errors instanceof \WP_Error && !$errors->has_errors()) {
            self::$customerSignup = ['email'=>sanitize_email($email),'generated'=>$generated,'context'=>'account'];
        }
        return $errors;
    }
    /** Classic uses the final normalized posted data, not the My Account option. */
    public static function classicRegistration(#[\SensitiveParameter] array $data, \WP_Error $errors): void
    {
        self::$customerSignup = null;
        if (is_user_logged_in() || !empty($data['woocommerce_checkout_update_totals']) || (!WC()->checkout()->is_registration_required() && empty($data['createaccount']))) { return; }
        $email = sanitize_email((string)($data['billing_email']??''));
        $generated = empty($data['account_password']);
        self::registration($errors,'',$email,'checkout',$generated);
        if (!$errors->has_errors()) {
            self::$customerSignup = ['email'=>$email,'generated'=>$generated,'context'=>'checkout'];
        }
    }

    /** REST validation already resolved the actual checkout request schema. */
    public static function storeRegistration(mixed $response, array $handler, \WP_REST_Request $request): mixed
    {
        if ($request->get_route()==='/wc/store/v1/checkout' && $request->get_method()==='POST') {
            self::$storeCheckout = $request;
        }
        return $response;
    }

    public static function clearStoreRegistration(mixed $response, array $handler, \WP_REST_Request $request): mixed
    {
        if (self::$storeCheckout===$request) { self::$storeCheckout=null; }
        return $response;
    }
}
