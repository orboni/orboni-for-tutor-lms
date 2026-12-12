<?php

use Tutor\Ecommerce\CheckoutController;
use Tutor\Models\OrderModel;

defined('ABSPATH') || exit;

/**
 * The method in Tutor LMS: listed among its payment methods and settings,
 * offered at its checkout once configured, and the two addresses Orboni's
 * payment page sends the student back to.
 */
class Orboni_Tutor_Plugin
{
    /** The query argument of the return and back addresses. */
    public const ACTION_ARG = 'orboni-tutor';

    /**
     * On Tutor's checkout after the way back from a payment page: `1` when
     * the back link left it open for the coin chosen on it, `short` when that
     * page asks less than the order costs now.
     */
    public const LEFT_ARG = 'orboni-left';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public static function register()
    {
        add_filter('tutor_payment_gateways_with_class', [self::class, 'add_gateway_class']);
        add_filter('tutor_payment_gateways', [self::class, 'add_gateway_settings']);
        add_filter('tutor_default_automate_payment_gateways', [self::class, 'add_automate_gateway']);
        add_filter('tutor_payment_method_labels', [self::class, 'add_label']);
        add_filter('tutor_order_placement_success_message', [self::class, 'success_message'], 10, 3);

        add_action('template_redirect', [self::class, 'on_return'], 1);
        add_action('tutor_before_checkout_order_details', [self::class, 'left_open_notice']);
        add_action('admin_notices', [self::class, 'settings_notices']);
        // Before Tutor LMS Pro's own handler, which removes its gateways' plugins.
        add_action('wp_ajax_tutor_remove_payment_gateway', [self::class, 'remove_from_settings'], 1);

        Orboni_Tutor_Orders::register();
    }

    /**
     * @param  array<string, array<string, string>>  $gateways
     * @return array<string, array<string, string>>
     */
    public static function add_gateway_class($gateways)
    {
        $gateways[Orboni_Tutor_Settings::ID] = [
            'gateway_class' => Orboni_Tutor_Gateway::class,
            'config_class' => Orboni_Tutor_Config::class,
        ];

        return $gateways;
    }

    /**
     * The method in Tutor LMS → Settings → Payment Methods, with its fields.
     *
     * @param  list<array<string, mixed>>  $gateways
     * @return list<array<string, mixed>>
     */
    public static function add_gateway_settings($gateways)
    {
        $gateways[] = [
            'name' => Orboni_Tutor_Settings::ID,
            'label' => self::label(),
            'is_installed' => true,
            'is_plugin_active' => true,
            'is_active' => Orboni_Tutor_Settings::is_active(),
            'icon' => self::icon(),
            'support_subscription' => false,
            'fields' => Orboni_Tutor_Settings::form_fields(),
        ];

        return $gateways;
    }

    /**
     * @param  array<string, array<string, mixed>>  $gateways
     * @return array<string, array<string, mixed>>
     */
    public static function add_automate_gateway($gateways)
    {
        $gateways[Orboni_Tutor_Settings::ID] = [
            'label' => self::label(),
            'is_active' => Orboni_Tutor_Settings::is_active(),
            'icon' => self::icon(),
            'support_subscription' => false,
        ];

        return $gateways;
    }

    /**
     * Remove on the method's card in Tutor's settings: the card goes, and its
     * saved key and secrets with it, as Tutor's form then saves the list
     * without it; the plugin stays, and the card comes back, empty and
     * switched off, on the next visit. Tutor LMS answers Remove only for
     * its own gateways.
     */
    public static function remove_from_settings()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- which method, read before Tutor's own nonce check below.
        $slug = isset($_POST['slug']) ? sanitize_key(wp_unslash($_POST['slug'])) : '';
        if ($slug !== Orboni_Tutor_Settings::ID) {
            return;
        }
        if (! tutor_utils()->is_nonce_verified() || ! current_user_can('manage_options')) {
            wp_send_json(['status_code' => 403, 'message' => __('You are not allowed to do this.', 'orboni-for-tutor-lms'), 'data' => null], 403);
        }

        wp_send_json(['status_code' => 200, 'message' => __('Crypto was removed from the payment methods, with its keys. Deactivate Orboni for Tutor LMS to take it away for good.', 'orboni-for-tutor-lms'), 'data' => null], 200);
    }

    /** @param  array<string, string>  $labels */
    public static function add_label($labels)
    {
        $labels[Orboni_Tutor_Settings::ID] = self::label();

        return $labels;
    }

    private static function label()
    {
        return __('Crypto (USDT, USDC, BTC and more)', 'orboni-for-tutor-lms');
    }

    private static function icon()
    {
        return esc_url_raw(ORBONI_TUTOR_URL.'assets/images/orboni.svg');
    }

    /** Where Orboni's payment page sends the student, with the page's id: `return` once paid, `cancel` by its back link. */
    public static function return_url($order_id, $action, $session = '')
    {
        $url = add_query_arg([
            self::ACTION_ARG => $action,
            'order' => (int) $order_id,
            'key' => Orboni_Tutor_Orders::token($order_id),
        ], home_url('/'));

        // Added as it is: the placeholder's braces are what Orboni looks for.
        return $session !== '' ? $url.'&session='.$session : $url;
    }

    /**
     * The student back from the payment page. The page they come from (the
     * order's current one when the address does not name one of its own)
     * is read and applied first, so the order is right even before the
     * webhook comes, or without one; then: paid or on its way → Tutor's
     * "Order Confirmed" page; still open → that same payment page, never
     * a newer one; ran out → Tutor's "Payment failed" page, saying the order
     * can be paid again. By the page's back link that page, and no other, is
     * closed while nobody may be paying it (this order's, open, nothing paid,
     * within its time, no coin chosen on it), and an unpaid order goes back
     * to Tutor's checkout for it, to pay again or another way; a page with a
     * coin chosen is left open, with a line once; a payment on it (on its
     * way, part paid, paid) leaves it as it is, and the student goes where a
     * paid order goes.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page; the order's own random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET['order'], $_GET['key'])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $order_id = absint(wp_unslash($_GET['order']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $from = isset($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel'], true)) {
            return;
        }

        nocache_headers();
        $order = Orboni_Tutor_Orders::get($order_id);
        $token = $order ? (string) Orboni_Tutor_Orders::meta($order_id, Orboni_Tutor_Orders::META_TOKEN) : '';
        if (! $order || $token === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        // The page the student left, when it is one of the order's own; otherwise its current one.
        $id = in_array($from, Orboni_Tutor_Orders::sessions($order_id), true) ? $from : (string) Orboni_Tutor_Orders::meta($order_id, Orboni_Tutor_Orders::META_SESSION);
        $secret = Orboni_Tutor_Settings::secret_key();
        $session = null;
        $result = '';
        $spared = false;
        if ($id !== '' && $secret !== '' && ($order->payment_status !== OrderModel::PAYMENT_PAID || Orboni_Tutor_Orders::unfinished($order_id))) {
            $api = new Orboni_Tutor_Api($secret);
            [$result, $session] = Orboni_Tutor_Orders::sync($order_id, $id);
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the student.
                $read = $api->get_session($id);
                $session = is_wp_error($read) ? null : $read;
            }
            // By its back link the page is closed only while nobody may be paying it, as Orboni shows it
            // just now: this order's, open, nothing paid, within its time, no coin chosen on it. Orboni's
            // page offers the link while a payment confirms too, and closing any page, run out ones
            // included, would hold what is on it, or still comes, for review. With a coin chosen an
            // address was shown, and the student may have sent the payment from an exchange.
            if ($action === 'cancel' && $result === 'applied' && Orboni_Tutor_Orders::picking($order, $session)) {
                $spared = true;
                if (Orboni_Tutor_Orders::spare($order_id, $id)) {
                    if (Orboni_Tutor_Orders::covers(Orboni_Tutor_Orders::get($order_id) ?: $order, $session)) {
                        /* translators: %s: Orboni checkout session id */
                        $line = __('The student went back from the Orboni payment page (session %s) after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still pays this order.', 'orboni-for-tutor-lms');
                    } else {
                        /* translators: %s: Orboni checkout session id */
                        $line = __('The student went back from the Orboni payment page (session %s) after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. It no longer asks what this order costs now, so a payment that arrives on it does not pay the order by itself: a line here says so.', 'orboni-for-tutor-lms');
                    }
                    Orboni_Tutor_Orders::note($order_id, sprintf($line, $id));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_Tutor_Orders::untouched($order, $session)) {
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_Tutor_Log::error(sprintf('Order %d: the student went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    [$result, $session] = Orboni_Tutor_Orders::sync($order_id, $id);
                    if ($result === 'applied' && ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'unpaid') {
                        Orboni_Tutor_Orders::note($order_id, __('The student left the Orboni payment page by its back link; the page was closed.', 'orboni-for-tutor-lms'));
                    }
                }
            }
            $order = Orboni_Tutor_Orders::get($order_id) ?: $order;
        }

        // Cancelled (or in the trash) by the site: it cannot be paid, whatever is on its pages.
        if (in_array($order->order_status, [OrderModel::ORDER_CANCELLED, OrderModel::ORDER_TRASH], true)) {
            self::to_placement(OrderModel::ORDER_PLACEMENT_FAILED, $order_id, __('This order was cancelled, so it can no longer be paid. If you already sent a payment for it, please contact us: what you sent is not lost.', 'orboni-for-tutor-lms'));
        }

        // Part paid on the page they came back from, still open and asking what the order costs: back
        // to it, where the rest is asked for, by its back link too (Pay is refused while the order is
        // Pending, and Tutor's pages could not lead back to it).
        if ($order->payment_status === OrderModel::PAYMENT_PENDING && self::open_page($order, $session, $id) && ($session['payment_status'] ?? '') === 'partially_paid') {
            self::to_page($session['url']);
        }

        // Paid, but not on the order yet (a step to be tried again): never "Payment failed".
        $arrived = is_array($session) && Orboni_Tutor_Payment::money_moving($session);
        if ($arrived || in_array($order->payment_status, [OrderModel::PAYMENT_PAID, OrderModel::PAYMENT_PENDING], true)) {
            self::to_placement(OrderModel::ORDER_PLACEMENT_SUCCESS, $order_id);
        }

        // The page they came from, still open, asking less than the order costs now (its total
        // raised since): never sent back to it, nor told that a payment on it pays the order.
        $short = is_array($session) && ($session['id'] ?? '') === $id && ($session['status'] ?? '') === 'open'
            && ($action === 'return' || $spared) && ! Orboni_Tutor_Orders::covers($order, $session);

        // Still open: the page they came from, never another, whatever time it has left.
        if ($action === 'return' && self::open_page($order, $session, $id)) {
            self::to_page($session['url']);
        }

        if (($action === 'cancel' || $short) && is_user_logged_in() && OrderModel::get_valid_incomplete_order($order_id, get_current_user_id())) {
            $args = ['order_id' => $order_id];
            if ($short) {
                $args[self::LEFT_ARG] = 'short';
            } elseif ($spared) {
                $args[self::LEFT_ARG] = 1;
            }
            wp_safe_redirect(add_query_arg($args, CheckoutController::get_page_url()), 303);
            exit;
        }

        if ($short) {
            $said = __('The payment page you left no longer matches what this order costs. If you already sent a payment to that page, please contact us: what you sent is not lost. Otherwise pay the order from your order list, with crypto or another way.', 'orboni-for-tutor-lms');
        } elseif (! is_array($session) && $result !== 'gone' && $id !== '' && $secret !== '') {
            // Orboni could not be read: nothing is said to be paid or not.
            $said = __('Your payment could not be checked just now. If you paid, the order is confirmed by itself once the payment is final; otherwise pay it from your order list.', 'orboni-for-tutor-lms');
        } elseif ($spared) {
            $said = __('If you already sent the payment to the page you left, it pays this order once it is confirmed. Otherwise the order stays unpaid: pay it from your order list, with crypto or another way.', 'orboni-for-tutor-lms');
        } elseif ($action === 'cancel') {
            $said = __('The crypto payment was cancelled. The order stays unpaid: pay it from your order list, with crypto or another way.', 'orboni-for-tutor-lms');
        } else {
            $said = __('The payment page closed before a payment arrived. The order stays unpaid: pay it again from your order list.', 'orboni-for-tutor-lms');
        }
        self::to_placement(OrderModel::ORDER_PLACEMENT_FAILED, $order_id, $said);
    }

    /**
     * Above the order on Tutor's checkout, when the student came back by the
     * payment page's back link and that page was left open for the coin
     * chosen on it: a payment already sent to it still counts. Only for the
     * student's own unpaid order paid with Crypto.
     */
    public static function left_open_notice()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- which notice to show on the student's own order, read only.
        if (! isset($_GET[self::LEFT_ARG], $_GET['order_id'])) {
            return;
        }
        $order = Orboni_Tutor_Orders::get(absint(wp_unslash($_GET['order_id'])));
        $short = sanitize_key(wp_unslash($_GET[self::LEFT_ARG])) === 'short';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! $order || $order->payment_method !== Orboni_Tutor_Settings::ID || $order->payment_status !== OrderModel::PAYMENT_UNPAID || ! self::is_students($order)) {
            return;
        }

        $said = $short
            ? __('The payment page you left no longer matches what this order costs. If you already sent a payment to that page, please contact us: what you sent is not lost. Otherwise pay it here, with crypto or another way.', 'orboni-for-tutor-lms')
            : __('If you already sent the payment to the page you left, it pays this order once it is confirmed. Otherwise pay it here, with crypto or another way.', 'orboni-for-tutor-lms');
        echo '<div class="tutor-alert tutor-warning tutor-mb-24"><div class="tutor-alert-text">'.esc_html($said).'</div></div>';
    }

    /**
     * The page the student came back from, still open (whatever time it has
     * left), with its address, and asking what the order costs now.
     *
     * @param  object  $order  the order's row
     * @param  mixed  $session
     */
    private static function open_page($order, $session, $id)
    {
        return is_array($session) && ($session['id'] ?? '') === $id && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null) && Orboni_Tutor_Orders::covers($order, $session);
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    private static function to_page($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });
        wp_safe_redirect($url, 303);
        exit;
    }

    /** Tutor's own "Order Confirmed" or "Payment failed" page for the order. */
    public static function to_placement($status, $order_id, $message = '')
    {
        $args = ['tutor_order_placement' => $status, 'order_id' => (int) $order_id];
        if ($message !== '') {
            $args['error_message'] = rawurlencode($message);
        }
        wp_safe_redirect(add_query_arg($args, home_url('/')), 303);
        exit;
    }

    /**
     * The line under "Order Confirmed" while an Orboni payment is not final:
     * Tutor's own says an email is on its way.
     */
    public static function success_message($message, $order_id, $order_status = null)
    {
        $order = Orboni_Tutor_Orders::get((int) $order_id);
        if (! $order || $order->payment_method !== Orboni_Tutor_Settings::ID || ! self::is_students($order)
            || ($order->payment_status !== OrderModel::PAYMENT_PENDING && ! Orboni_Tutor_Orders::unfinished($order_id))) {
            return $message;
        }

        // True for what the order waits for: money on its way is not money held by the site, part of it, less than it
        // costs, or money that left the chain (a paid order being taken back included).
        switch (Orboni_Tutor_Orders::waits_for($order)) {
            case 'held':
                return __('Your payment arrived and waits for a check by the site. The order will be confirmed, and your course will open, once it is accepted; you can close this page.', 'orboni-for-tutor-lms');
            case 'part':
                return __('Part of your payment arrived. If the payment page is still open, send the rest there: the order will be confirmed, and your course will open, once all of it has arrived. Otherwise please contact us about this order: what you sent is not lost.', 'orboni-for-tutor-lms');
            case 'short':
                return __('Your payment arrived, but it does not match what this order costs now. Please contact us about this order: what you sent is not lost.', 'orboni-for-tutor-lms');
            case 'part_closed':
                return __('Part of your payment arrived before the payment page closed. Please contact us about this order before paying again: what you sent is not lost.', 'orboni-for-tutor-lms');
            case 'reversing':
                return __('Your payment is no longer confirmed on the network. Please contact us about this order.', 'orboni-for-tutor-lms');
            case 'reversed':
                return __('Your payment is no longer confirmed on the network, so your access to the course is paused. Please contact us about this order.', 'orboni-for-tutor-lms');
        }

        return __('Your payment is on its way. The order will be confirmed as soon as the network confirms the transfer, and your course will open then; you can close this page.', 'orboni-for-tutor-lms');
    }

    private static function is_students($order)
    {
        return is_user_logged_in() && get_current_user_id() === (int) $order->user_id;
    }

    /** On Tutor's payment settings: what keeps crypto from the checkout, and test mode. */
    public static function settings_notices()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- which settings screen is open, read only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab_page']) ? sanitize_key(wp_unslash($_GET['tab_page'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($page !== 'tutor_settings' || $tab !== 'ecommerce_payment' || ! current_user_can('manage_options')) {
            return;
        }

        $notices = [];
        $currency = Orboni_Tutor_Settings::currency();
        if (! Orboni_Tutor_Settings::supports_currency($currency)) {
            $notices[] = ['warning', sprintf(
                /* translators: 1: the store's currency code, e.g. ARS, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, this site\'s currency: crypto is not offered at checkout. It takes %2$s.', 'orboni-for-tutor-lms'),
                $currency,
                implode(', ', array_keys(Orboni_Tutor_Settings::CURRENCIES))
            )];
        }

        $key = Orboni_Tutor_Settings::saved_secret_key();
        if ($key !== '' && Orboni_Tutor_Settings::secret_key() === '') {
            $notices[] = ['error', __('The Crypto method\'s secret key is not one: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work). Crypto is not offered at checkout until it is.', 'orboni-for-tutor-lms')];
        }
        $webhook = Orboni_Tutor_Settings::saved_webhook_secret();
        if ($webhook !== '' && Orboni_Tutor_Settings::webhook_secret() === '') {
            $notices[] = ['error', __('The Crypto method\'s webhook signing secret starts with whsec_: until it does, webhooks are refused, and orders are marked paid only when the student comes back or by a check a few minutes later.', 'orboni-for-tutor-lms')];
        }
        if (get_option('permalink_structure') === '') {
            $notices[] = ['warning', sprintf(
                /* translators: %s: this site's webhook address */
                __('This site uses plain permalinks, so the Webhook URL Tutor shows for Crypto does not answer. Add this address in the Orboni dashboard instead: %s', 'orboni-for-tutor-lms'),
                Orboni_Tutor_Settings::webhook_url()
            )];
        }
        if (strpos(Orboni_Tutor_Settings::secret_key(), 'sk_test_') === 0) {
            $notices[] = ['info', __('Crypto is in test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-tutor-lms')];
        }

        foreach ($notices as [$type, $text]) {
            echo '<div class="notice notice-'.esc_attr($type).'"><p>'.esc_html($text).'</p></div>';
        }
    }
}
