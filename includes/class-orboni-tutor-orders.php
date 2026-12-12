<?php

use TUTOR\Earnings;
use Tutor\Ecommerce\HooksHandler;
use Tutor\Models\CourseModel;
use Tutor\Models\OrderActivitiesModel;
use Tutor\Models\OrderMetaModel;
use Tutor\Models\OrderModel;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its Tutor LMS order. The one
 * place an order changes for a payment: the webhook, the buyer's return, the
 * page's back link and the scheduled check all come here with the session as
 * Orboni shows it now, so the order follows the payment whatever arrives
 * first, twice or out of order.
 *
 * - complete + paid → Paid (Tutor completes the order and enrols the student);
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the merchant's review (held) → payment Pending, with what happened;
 * - expired with nothing paid → a line; the order stays unpaid, so the
 *   student can pay it again from the order list;
 * - a paid order goes back to Pending only when Orboni says money that paid
 *   it left the chain (a `payment_reversed` event, or `review_reason` on the
 *   session); nothing else downgrades it.
 *
 * What Tutor does for a payment is read back from the database. A step it
 * did not do is tried again by the next webhook, return or check, and is
 * kept with the order ({@see META_STEP}) until all of them are done.
 *
 * Every line goes into the order's history in Tutor's admin; the student
 * hears only Tutor's own emails.
 */
class Orboni_Tutor_Orders
{
    /** The session the order is paid on now. */
    public const META_SESSION = 'orboni_session_id';

    /** Every session made for the order: a buyer may still pay an older one. */
    public const META_SESSIONS = 'orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit, and its currency. */
    public const META_AMOUNT = 'orboni_amount';

    public const META_ATTEMPT = 'orboni_attempt';

    public const META_EXPIRES = 'orboni_expires_at';

    /** What was last applied, by page: "status:payment_status". The same state twice adds no second line. */
    public const META_STATE = 'orboni_state';

    /** How far Tutor got with the order's payment, or with taking it back (the constants below). */
    public const META_STEP = 'orboni_step';

    /** The webhook events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = 'orboni_events';

    /** The random key the return and back addresses carry. */
    public const META_TOKEN = 'orboni_token';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = 'orboni_alerted';

    /** The pages the back link left open for the coin chosen on them, said once each. */
    public const META_SPARED = 'orboni_spared';

    /** Set once the order is known to have been marked paid by hand ({@see by_hand()}): its pages are only said from then on. */
    public const META_BY_HAND = 'orboni_by_hand';

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    /** The order is being marked paid; then it is, and its student is being enrolled; then all is done. */
    private const PAYING = 'paying';

    private const ENROLLING = 'enrolling';

    private const PAID = 'paid';

    /** The order is being taken back; then it is, and its enrolments are being ended; then all is done. */
    private const REVERSING = 'reversing';

    private const UNENROLLING = 'unenrolling';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_tutor_check_order';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages read by a check: a student may have paid an older one. */
    private const PAGES_READ = 10;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var array<int, bool> the orders Tutor's own step has run for in this request */
    private static $run = [];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // Cancelled or trashed in Tutor's admin, one order or many: after Tutor's own handler.
        add_action('tutor_order_payment_status_changed', [self::class, 'cancelled'], 20, 1);
        // A paid order set to another status: Tutor's Mark as unpaid or Cancel, another plugin.
        add_action('tutor_order_payment_status_changed', [self::class, 'set_back'], 20, 1);
        // Deleted for good (the bulk Delete, Tutor's only way): before the rows go.
        add_action('tutor_before_order_bulk_action', [self::class, 'deleting'], 10, 2);
    }

    /** The order's own row, fresh from the database: id, user_id, order_status, payment_status, total_price… */
    public static function get($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tutor's own orders table, read fresh under the order's lock.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}tutor_orders WHERE id = %d", (int) $order_id));

        return $row ?: null;
    }

    /** @return mixed the meta's value, or null */
    public static function meta($order_id, $key)
    {
        $row = OrderMetaModel::get_meta((int) $order_id, $key);

        return $row ? maybe_unserialize($row->meta_value) : null;
    }

    public static function set_meta($order_id, $key, $value)
    {
        OrderMetaModel::update_meta((int) $order_id, $key, $value);
    }

    /** @return list<string> */
    public static function sessions($order_id)
    {
        $known = self::meta($order_id, self::META_SESSIONS);

        return is_array($known) ? array_values(array_filter($known, 'is_string')) : [];
    }

    /** The order's random key for its return and back addresses, made the first time it is asked. */
    public static function token($order_id)
    {
        $token = (string) self::meta($order_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($order_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /** A line in the order's history, which Tutor's admin shows on the order. */
    public static function note($order_id, $message)
    {
        // phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a row of Tutor's own order history table, not a WordPress meta query.
        (new OrderActivitiesModel)->add_order_meta((object) [
            'order_id' => (int) $order_id,
            'meta_key' => OrderActivitiesModel::META_KEY_HISTORY,
            'meta_value' => $message,
        ]);
        // phpcs:enable
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the student's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or `gone`
     *                                                        (Orboni has no such session for this key); or, to be tried again,
     *                                                        `busy`, `unavailable` (Orboni did not answer) or `failed`. Then the
     *                                                        session, when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_tutor_lock_'.$order_id;
        if (! Orboni_Tutor_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $order = self::get($order_id);
            if (! $order) {
                self::read(null);

                return ['none', null];
            }

            $taken = self::read(self::meta($order_id, self::META_EVENTS));
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_Tutor_Api(Orboni_Tutor_Settings::secret_key()))->get_session($session_id);
            if (is_wp_error($read) && Orboni_Tutor_Payment::not_found($read)) {
                // Not this key's (test and live switched, a site moved): asking again finds no more.
                Orboni_Tutor_Log::error(sprintf('Order %d: Orboni has no session %s for this key.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_Tutor_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_meta($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_Tutor_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_Tutor_Lock::release($lock);
        }
    }

    /**
     * What the database just answered, when it did: a read that failed looks
     * like an order without meta, or a student without an enrolment.
     *
     * @template T
     *
     * @param  T  $answer
     * @return T
     *
     * @throws RuntimeException when the last query failed
     */
    private static function read($answer)
    {
        global $wpdb;

        if ((string) $wpdb->last_error !== '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught in sync() and written to the log.
            throw new RuntimeException('The database refused a read: '.$wpdb->last_error);
        }

        return $answer;
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the buyer never comes back.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes to `$longest`. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the newest page ended. For three days after it,
     * or, for a payment watched ({@see on_watch()}), for as long as it is
     * watched: a read that fails then is the only one left.
     */
    private static function check_again($order_id)
    {
        $past = time() - (int) self::meta($order_id, self::META_EXPIRES);
        if (self::on_watch($order_id)) {
            self::watch($order_id, $past);
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /**
     * A payment on its way, held for the merchant's review, or part paid on
     * a page still open, for an order that still waits for it (money on its
     * way, for any order: on another page of a paid one): read back
     * again, further apart the longer ago its page ended, for 14 days, so
     * the order is marked paid once it is final even when no webhook comes.
     * Orboni watches a transfer on its way that long, and held money
     * completes only once the merchant accepts it.
     *
     * @param  array<string, mixed>  $session  as just applied
     */
    private static function keep_watching($order_id, array $session)
    {
        if (! self::watched(self::state($session))) {
            return;
        }

        $order = self::get($order_id);
        // Money on its way is watched whatever the order is: on another page of a paid order, its loss
        // records no event at Orboni, and only a read-back can say it (its line promises one).
        if (! $order || ! self::belongs($order, $session) || (! self::waits($order) && ($session['payment_status'] ?? '') !== 'processing')) {
            return;
        }

        self::watch($order_id, time() - (int) ($session['expires_at'] ?? 0));
    }

    /** A page in that state ("status:payment_status") is watched: money on its way, held, or part paid while it is open. */
    private static function watched($state)
    {
        [$status, $payment] = explode(':', (string) $state) + ['', ''];

        return in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open');
    }

    /** Still waiting for its payment: not cancelled or in the trash, not paid or refunded. */
    private static function waits($order)
    {
        return ! in_array($order->order_status, [OrderModel::ORDER_CANCELLED, OrderModel::ORDER_TRASH], true)
            && ! in_array($order->payment_status, [OrderModel::PAYMENT_PAID, OrderModel::PAYMENT_REFUNDED, OrderModel::PAYMENT_PARTIALLY_REFUNDED], true);
    }

    /** One of the order's pages, as last applied, is watched, and the order still waits for it (or it is money on its way, whatever the order is). */
    private static function on_watch($order_id)
    {
        foreach (self::states($order_id) as $state) {
            if (self::watched($state)) {
                $order = self::get($order_id);

                // Not read now: as it was last seen. Money on its way, whatever the order is.
                return ! $order || self::waits($order) || in_array('processing', array_map(static function ($kept) {
                    return (explode(':', (string) $kept) + ['', ''])[1];
                }, self::states($order_id)), true);
            }
        }

        return false;
    }

    /**
     * The next read-back of a watched payment, `$since` seconds after its
     * page ended (the newest page, after a read that failed): until
     * WATCH_DAYS after it.
     */
    private static function watch($order_id, $since)
    {
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($order_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [$order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** A scheduled read-back: every page of the order, the oldest first. */
    public static function check($order_id)
    {
        $order_id = (int) $order_id;
        if (! self::get($order_id) || Orboni_Tutor_Settings::secret_key() === '') {
            return;
        }

        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            self::sync($order_id, $id);
        }
    }

    /**
     * An order cancelled or put in the trash in Tutor's admin: its pages are
     * closed at Orboni while they may still be paid (`close_pages()`).
     *
     * @param  int  $order_id
     */
    public static function cancelled($order_id)
    {
        $order_id = (int) $order_id;
        $order = Orboni_Tutor_Settings::secret_key() !== '' ? self::get($order_id) : null;
        if (! $order || ! in_array($order->order_status, [OrderModel::ORDER_CANCELLED, OrderModel::ORDER_TRASH], true)) {
            return;
        }

        self::close_pages($order_id, (string) $order->order_status, true);
    }

    /**
     * A paid order moved by someone else to a status that is not paid:
     * Tutor's Mark as unpaid or Cancel, another plugin, a change made on
     * purpose. Nothing is changed back: a line says so, and the site's admin
     * gets one email, once for each status. Not a refund or the trash, which
     * nobody makes by mistake, and not this plugin's own change after money
     * left the chain, made while its step says so. Tutor tells its listeners
     * of a bulk action on every order chosen, changed or not. Under the
     * order's lock, as the read-backs write what was emailed too: waited for
     * two seconds at most, then without it.
     *
     * @param  int  $order_id
     */
    public static function set_back($order_id)
    {
        $order_id = (int) $order_id;
        $locked = false;
        try {
            $order = self::get($order_id);
            if (! $order || self::step($order_id) !== self::PAID || ! in_array((string) $order->transaction_id, self::sessions($order_id), true)
                || $order->order_status === OrderModel::ORDER_TRASH
                || in_array($order->payment_status, [OrderModel::PAYMENT_REFUNDED, OrderModel::PAYMENT_PARTIALLY_REFUNDED], true)
                || ($order->order_status === OrderModel::ORDER_COMPLETED && $order->payment_status === OrderModel::PAYMENT_PAID)) {
                return;
            }

            // The order's lock, so that what was emailed is not written by two requests at once; a short wait, never more.
            $lock = 'orboni_tutor_lock_'.$order_id;
            $locked = Orboni_Tutor_Lock::take($lock);
            for ($try = 0; ! $locked && $try < 8; $try++) {
                usleep(250000);
                $locked = Orboni_Tutor_Lock::take($lock);
            }
            $now = $order->order_status === OrderModel::ORDER_CANCELLED ? (string) $order->order_status : (string) $order->payment_status;
            $text = sprintf(
                /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Unpaid" or "Cancelled" */
                __('This order was paid with crypto (Orboni payment page %1$s), and it has just been set to %2$s (Mark as unpaid or Cancel in Tutor LMS, another plugin, or a change made on purpose). Check that it should not be paid; nothing was changed back.', 'orboni-for-tutor-lms'),
                (string) $order->transaction_id,
                method_exists(tutor_utils(), 'translate_dynamic_text') ? wp_strip_all_tags(tutor_utils()->translate_dynamic_text($now)) : ucfirst($now)
            );
            if (self::alert($order_id, 'set_back:'.$order->transaction_id.':'.$order->order_status.':'.$order->payment_status, $text)) {
                self::note($order_id, $text);
            }
        } catch (Throwable $e) {
            // A listener of Tutor's: the change itself goes on.
            Orboni_Tutor_Log::error(sprintf('Order %d: set to another status after it was paid, but that could not be noted: %s', $order_id, $e->getMessage()));
        } finally {
            // Only when taken here: a step of this same request may hold it, and it is that step's.
            if ($locked) {
                Orboni_Tutor_Lock::release('orboni_tutor_lock_'.$order_id);
            }
        }
    }

    /**
     * An email to the site's admin address, once an order and reason: what
     * needs their attention, and the order's page in Tutor's admin.
     *
     * @return bool false when that reason was mailed about before
     */
    private static function alert($order_id, $reason, $text)
    {
        $order_id = (int) $order_id;
        $alerted = self::meta($order_id, self::META_ALERTED);
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::set_meta($order_id, self::META_ALERTED, $alerted);

        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: order number */
                __('[%1$s] A crypto payment needs your attention: order #%2$s', 'orboni-for-tutor-lms'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                (string) $order_id
            ), $text."\n\n".sprintf(
                /* translators: %s: the order's page in Tutor LMS's admin */
                __('The order: %s', 'orboni-for-tutor-lms'),
                admin_url('admin.php?page=tutor_orders&action=edit&id='.$order_id)
            )."\n");
            Orboni_Tutor_Log::info(sprintf('Order %d: the site\'s admin was %s (%s).', $order_id, $sent ? 'emailed' : 'not emailed: wp_mail() failed', $reason));
        } catch (Throwable $e) {
            // Another plugin's mailer: the line on the order says it all the same.
            Orboni_Tutor_Log::error(sprintf('Order %d: the email to the site\'s admin failed: %s', $order_id, $e->getMessage()));
        }

        return true;
    }

    /**
     * Orders deleted for good with Tutor's bulk Delete, told before their
     * rows and their history go: their pages are closed as a cancelled
     * order's are. A deleted order keeps no history, so only the log says
     * what was done.
     *
     * @param  string  $bulk_action
     * @param  array<int, int|string>  $bulk_ids
     */
    public static function deleting($bulk_action, $bulk_ids = [])
    {
        if ($bulk_action !== 'delete' || ! is_array($bulk_ids) || Orboni_Tutor_Settings::secret_key() === '') {
            return;
        }

        foreach ($bulk_ids as $order_id) {
            if ((int) $order_id > 0) {
                self::close_pages((int) $order_id, 'deleted', false);
            }
        }
    }

    /**
     * The pages of an order that no longer waits for them (cancelled, in the
     * trash, deleted for good), closed at Orboni while they may still be
     * paid. That is while one is open, and for a day after it expired:
     * Orboni completes a payment that arrives that late, which would mark
     * the order paid. Closed, what arrives is held for the merchant's review
     * in the Orboni dashboard. A page paid meanwhile stays paid: the webhook
     * or a check says so on the order.
     *
     * A payment already on a page is never turned into one held for review:
     * on its way, part paid while the page is open, or paid and not recorded
     * here yet, the page is left as it is, and a line says so. Tutor tells
     * its listeners after a cancel, so this is all that can be done for it.
     *
     * It is asked inside the admin's request: each page is asked once, with
     * a short wait, and once Orboni is not reached no other page of this
     * request is asked (a page that cannot be read is never closed unread; a
     * line says to check it). A page this site last saw run out or paid, of
     * an order whose newest page ended more than LATE_HOURS ago, is not
     * asked about: a bulk action on old orders sends nothing to Orboni.
     *
     * @param  int  $order_id
     * @param  string  $why  for the log: the order's new status, or "deleted"
     * @param  bool  $noted  whether the order takes a line in its history: not while it is deleted
     */
    private static function close_pages($order_id, $why, $noted)
    {
        $secret = Orboni_Tutor_Settings::secret_key();
        if ($secret === '' || self::sessions($order_id) === []) {
            return;
        }

        $api = new Orboni_Tutor_Api($secret, true);
        $states = self::states($order_id);
        $ended = (int) self::meta($order_id, self::META_EXPIRES) < time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $seen = (string) ($states[$id] ?? '');
            $was = explode(':', $seen)[0];
            if ($was === 'complete' || ($ended && $was !== '' && $was !== 'open')) {
                continue;
            }
            try {
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    // Orboni has no such page: nothing can be paid on it. Otherwise it is not
                    // closed unread, as it may have money on its way; nothing asks again.
                    if (! Orboni_Tutor_Payment::not_found($session)) {
                        Orboni_Tutor_Log::error(sprintf('Order %d: %s, but session %s could not be read, so it was not closed: %s', $order_id, $why, $id, $session->get_error_message()));
                        if ($noted) {
                            self::note($order_id, sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it, so that money sent to it later is held for your review.', 'orboni-for-tutor-lms'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                if (! self::belongs((object) ['id' => $order_id], $session)) {
                    // Another site's or another order's, such as in a copy of this site's database: never closed from here.
                    Orboni_Tutor_Log::error(sprintf('Order %d: %s, but session %s is not this order\'s, so it was not closed.', $order_id, $why, $id));

                    continue;
                }
                if (self::moving($session, $seen)) {
                    $said = sprintf('Order %d: %s, but money is on its way on session %s; it was not closed.', $order_id, $why, $id);
                    if ($noted) {
                        Orboni_Tutor_Log::info($said);
                        self::note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment, but money is on its way on its Orboni payment page %s, so the page was not closed. Check the payment in the Orboni dashboard.', 'orboni-for-tutor-lms'),
                            $id
                        ));
                    } else {
                        // No line can say it: always in the log.
                        Orboni_Tutor_Log::error($said);
                    }

                    continue;
                }
                if (! self::payable($session)) {
                    continue;
                }

                $session = $api->expire_session($id);
                if (is_wp_error($session)) {
                    if (! Orboni_Tutor_Payment::not_found($session)) {
                        Orboni_Tutor_Log::error(sprintf('Order %d: %s, but session %s could not be closed: %s', $order_id, $why, $id, $session->get_error_message()));
                        if ($noted) {
                            self::note($order_id, sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so that money sent to it is held for your review.', 'orboni-for-tutor-lms'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($session['closed_at'])) {
                    Orboni_Tutor_Log::info(sprintf('Order %d: %s, so session %s was closed.', $order_id, $why, $id));
                    if ($noted) {
                        self::note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment: its Orboni payment page %s is closed, and money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-tutor-lms'),
                            $id
                        ));
                    }
                }
            } catch (Throwable $e) {
                // A listener of Tutor's: the cancel or the delete itself goes on.
                Orboni_Tutor_Log::error(sprintf('Order %d: %s, but session %s was not closed: %s', $order_id, $why, $id, $e->getMessage()));
            }
        }
    }

    /**
     * A page Orboni may still complete a payment on: open, or expired less
     * than LATE_HOURS ago, not closed and not held for review (Orboni does
     * not close one held: it answers it unchanged).
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return $status === 'open' || ($status === 'expired' && empty($session['closed_at']) && empty($session['needs_review'])
            && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS);
    }

    /**
     * Money on the page that closing it would turn into a payment held for
     * review: on its way, part paid while the page is open, or paid and not
     * recorded on the order yet.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $seen  the page's state as last applied
     */
    private static function moving(array $session, $seen)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')
            || (self::state($session) === 'complete:paid' && $seen !== 'complete:paid');
    }

    /** Paid or taken back, with a step Tutor has not done yet. */
    public static function unfinished($order_id)
    {
        return in_array(self::step($order_id), [self::PAYING, self::ENROLLING, self::REVERSING, self::UNENROLLING], true);
    }

    /** '' for an order paid before 1.0.2, which kept none. */
    private static function step($order_id)
    {
        return (string) self::read(self::meta($order_id, self::META_STEP));
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($order_id, $step)
    {
        self::set_meta($order_id, self::META_STEP, $step);
        if (self::step($order_id) !== $step) {
            throw new RuntimeException('The order\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($order_id, $step, array $session)
    {
        self::reach($order_id, $step);
        self::set_state($order_id, $session);
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /** @return array<string, string> by page */
    private static function states($order_id)
    {
        $kept = self::meta($order_id, self::META_STATE);
        if (is_array($kept)) {
            return $kept;
        }
        // Kept before 1.0.2: "id:status:payment_status" of the page read last.
        $parts = explode(':', (string) $kept);

        return count($parts) === 3 ? [$parts[0] => $parts[1].':'.$parts[2]] : [];
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_meta($order_id, self::META_STATE, $states);
    }

    /** Money arrived, or is on its way, on another of the order's pages. */
    private static function elsewhere($order_id, $id)
    {
        foreach (self::states($order_id) as $page => $state) {
            $payment = explode(':', $state)[1] ?? '';
            if ($page !== $id && in_array($payment, ['processing', 'partially_paid', 'held', 'paid'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * This order's session: made for it by this site. The webhook checks the
     * same before reading anything back, and a session read back is checked
     * again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($order, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, self::sessions($order->id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $order->id
            && Orboni_Tutor_Settings::is_site(((array) ($session['metadata'] ?? []))['tutor_site'] ?? '');
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the student may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  object  $order  the order's row
     * @param  array<string, mixed>|null  $session
     */
    public static function untouched($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on
     * it: the student may be paying it.
     *
     * @param  object  $order  the order's row
     * @param  array<string, mixed>|null  $session
     */
    public static function picking($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * A page that asks at least what the order costs now, in the store's
     * currency: only such a page pays it ({@see complete()}). The student is
     * never sent back to one that asks less (the order's total raised in the
     * admin since it was made).
     *
     * @param  object  $order  the order's row
     * @param  array<string, mixed>  $session
     */
    public static function covers($order, array $session)
    {
        $currency = Orboni_Tutor_Settings::currency();

        return strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) >= Orboni_Tutor_Settings::minor((float) $order->total_price, $currency);
    }

    /**
     * Whether the order's current page, as it was made, asks at least what
     * the order costs now (`covers()` without reading it back).
     *
     * @param  object  $order  the order's row
     */
    public static function asks_due($order)
    {
        $currency = Orboni_Tutor_Settings::currency();
        if (preg_match('/^(\d+)([a-z]+)$/', (string) self::meta((int) $order->id, self::META_AMOUNT), $priced) !== 1) {
            return false;
        }

        return strtoupper($priced[2]) === $currency && (int) $priced[1] >= Orboni_Tutor_Settings::minor((float) $order->total_price, $currency);
    }

    /**
     * What a Pending order of this plugin waits for, as its pages were last
     * applied, for what the student is told: `moving` (on its way, or paid
     * and being recorded), `held` (with the site, for its review), `part`
     * (part of it on a page still open), `short` (a page paid less than the
     * order costs now), `part_closed` (a page closed part paid), `reversing`
     * (the money that paid it left the chain, its taking back not finished)
     * or `reversed` (taken back: the enrolment paused).
     *
     * @param  object  $order  the order's row
     */
    public static function waits_for($order)
    {
        $order_id = (int) $order->id;
        $step = (string) self::meta($order_id, self::META_STEP);
        if (in_array($step, [self::PAYING, self::ENROLLING], true)) {
            return 'moving';
        }
        $states = self::states($order_id);
        if (in_array('processing', array_map(static function ($state) {
            return (explode(':', (string) $state) + ['', ''])[1];
        }, $states), true)) {
            return 'moving';
        }
        if (in_array($step, [self::REVERSING, self::UNENROLLING], true)) {
            return 'reversing';
        }
        if ($step === self::REVERSED_STEP) {
            return 'reversed';
        }
        $current = (string) self::meta($order_id, self::META_SESSION);
        foreach (['held' => ['open:held', 'expired:held', 'complete:held'], 'part' => ['open:partially_paid'], 'short' => ['complete:paid'], 'part_closed' => ['expired:partially_paid']] as $kind => $seen) {
            if (array_intersect($seen, $states) !== []) {
                // Part of it on the current page, which no longer asks what the order costs: the rest would not pay it.
                return $kind === 'part' && ($states[$current] ?? '') === 'open:partially_paid' && ! self::asks_due($order) ? 'short' : $kind;
            }
        }

        return 'moving';
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its line is written once however often the student
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        $spared = self::meta($order_id, self::META_SPARED);
        $spared = is_array($spared) ? array_values(array_filter($spared, 'is_string')) : [];
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_meta($order_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * @param  object  $order  the order's row
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($order, array $session, $event = '')
    {
        $order_id = (int) $order->id;
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order, $session)) {
            Orboni_Tutor_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));

            return;
        }

        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $taking_back = ! $paid_here && (string) $order->transaction_id === $id && in_array(self::step($order_id), [self::REVERSING, self::UNENROLLING], true);

        if ($taking_back || in_array($order->payment_status, [OrderModel::PAYMENT_PAID, OrderModel::PAYMENT_REFUNDED, OrderModel::PAYMENT_PARTIALLY_REFUNDED], true)) {
            self::follow($order, $session, $event);

            return;
        }

        if ((self::states($order_id)[$id] ?? '') === $state) {
            return;
        }

        if (in_array($order->order_status, [OrderModel::ORDER_CANCELLED, OrderModel::ORDER_TRASH], true)) {
            self::left_alone($order, $session);
        } elseif ($paid_here) {
            self::complete($order, $session);
        } else {
            self::unpaid($order, $session);
        }

        self::set_state($order_id, $session);
    }

    /**
     * Cancelled in the admin (or trashed) before the money came: not brought
     * back by itself. Money that arrives anyway is said, as the order is: a
     * cancelled one, or one in the trash.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order, array $session)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $trash = $order->order_status === OrderModel::ORDER_TRASH;
        $was = (explode(':', (string) (self::states($order_id)[$id] ?? '')) + ['', ''])[1];

        // That money gone (it left the chain, or never confirmed; Orboni sends no event for it): said, and
        // the order left as it is. An email only when money had arrived: one only on its way asked for nothing.
        if ($payment === 'unpaid' && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            $text = sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-tutor-lms'),
                $id
            ).' '.($trash
                ? __('The order was left in the trash, and nothing is to be sent back for it.', 'orboni-for-tutor-lms')
                : __('The order was left cancelled, and nothing is to be sent back for it.', 'orboni-for-tutor-lms'));
            self::note($order_id, $text);
            Orboni_Tutor_Log::error(sprintf('Order %d: the money on session %s (%s) of a cancelled order is gone.', $order_id, $id, $was));
            if ($was !== 'processing') {
                self::alert($order_id, 'vanished:'.$id.':'.$was, $text);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'partially_paid', 'held', 'paid'], true)) {
            return;
        }

        if ($payment === 'processing') {
            // On its way, nothing arrived yet: said again once it arrives, or if it never does (read back meanwhile).
            if ($trash) {
                /* translators: %s: Orboni session id */
                $text = __('A payment is on its way to Orboni session %s of this order, which is in the trash. Once it is final, or if it never arrives within two weeks of that page\'s end, a line here says so.', 'orboni-for-tutor-lms');
            } else {
                /* translators: %s: Orboni session id */
                $text = __('A payment is on its way to Orboni session %s of this cancelled order. Once it is final, or if it never arrives within two weeks of that page\'s end, a line here says so.', 'orboni-for-tutor-lms');
            }
            self::note($order_id, sprintf($text, $id));

            return;
        }
        if (($session['review_reason'] ?? '') === 'reversed') {
            // Part of what arrived left the chain: what changed, and what is left to settle; mailed again only for another amount.
            if ($trash) {
                /* translators: 1: Orboni session id, 2: the amount still counted as received, with its currency */
                $text = __('Part of the money that arrived on Orboni session %1$s for this order, which is in the trash, left the chain (a reorganisation or a double spend); %2$s still counts as received. The order was left in the trash: send back only that amount, or restore the order.', 'orboni-for-tutor-lms');
            } else {
                /* translators: 1: Orboni session id, 2: the amount still counted as received, with its currency */
                $text = __('Part of the money that arrived on Orboni session %1$s for this cancelled order left the chain (a reorganisation or a double spend); %2$s still counts as received. The order was left cancelled: send back only that amount, or restore the order.', 'orboni-for-tutor-lms');
            }
            $text = sprintf($text, $id, self::money($session, 'amount_received'));
            self::note($order_id, $text);
            self::alert($order_id, 'left_alone:'.$id.':reversed:'.self::money($session, 'amount_received'), $text);

            return;
        }
        if ($trash) {
            /* translators: 1: Orboni session id, 2: the amount received, with its currency */
            $text = __('A payment arrived for this order, which is in the trash, on Orboni session %1$s (%2$s received). The order was left in the trash: restore it, or send the money back from your wallet.', 'orboni-for-tutor-lms');
        } else {
            /* translators: 1: Orboni session id, 2: the amount received, with its currency */
            $text = __('A payment arrived for this cancelled order on Orboni session %1$s (%2$s received). The order was left cancelled: restore it, or send the money back from your wallet.', 'orboni-for-tutor-lms');
        }
        $text = sprintf($text, $id, self::money($session, 'amount_received'));
        self::note($order_id, $text);
        Orboni_Tutor_Log::error(sprintf('Order %d: paid on session %s after it was cancelled.', $order_id, $id));
        self::alert($order_id, 'left_alone:'.$id.':'.$payment, $text);
    }

    /**
     * What a session that has not paid the order says of it.
     *
     * @param  array<string, mixed>  $session
     */
    private static function unpaid($order, array $session)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $status = (string) ($session['status'] ?? '');

        switch ((string) ($session['payment_status'] ?? '')) {
            case 'processing':
                self::pending($order, $session, __('A payment is on the chain and waiting for confirmations. The order will be marked paid by itself once it is final.', 'orboni-for-tutor-lms'));

                return;

            case 'partially_paid':
                self::pending($order, $session, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the student (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-tutor-lms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the student for the rest.', 'orboni-for-tutor-lms'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::pending($order, $session, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is marked paid.', 'orboni-for-tutor-lms'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;
        }

        if ((string) ($session['payment_status'] ?? '') !== 'unpaid') {
            return;
        }
        // Judged by the page as just read: its state as last applied only says what money was on it.
        // `paid`: a page that paid less than the order came to, refused (the order kept Pending).
        $was = (explode(':', (string) (self::states($order_id)[$id] ?? '')) + ['', ''])[1];
        if (in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            self::vanished($order, $session, $was);

            return;
        }
        if ($status !== 'expired') {
            return;
        }

        // Ran out with nothing paid, money seen on another page before: unpaid
        // again, unless another page has money, or it was paid and taken back.
        if ($order->payment_status === OrderModel::PAYMENT_PENDING
            && in_array((string) $order->transaction_id, self::sessions($order_id), true)
            && self::step($order_id) !== self::REVERSED_STEP
            && ! self::elsewhere($order_id, $id)) {
            self::set_status($order, OrderModel::ORDER_INCOMPLETE, OrderModel::PAYMENT_UNPAID);
            $order = self::get($order_id);
        }
        if ($order->payment_status === OrderModel::PAYMENT_UNPAID && (string) self::meta($order_id, self::META_SESSION) === $id) {
            self::note($order_id, __('The Orboni payment page expired with nothing paid. The order stays unpaid: the student can pay it again from their order list.', 'orboni-for-tutor-lms'));
        }
    }

    /**
     * Money that was on the page, on its way, held, part paid or paid short
     * of the order, that Orboni no longer shows there: it left the chain, or
     * was never confirmed (Orboni falls back to unpaid). The order is let go
     * at once, whether the page is still open or not: unpaid again, so the
     * student can pay it from their order list, unless another of its pages
     * has money, or it was paid and taken back. A line says what happened,
     * and the site's admin gets one email.
     *
     * @param  array<string, mixed>  $session  as just read: unpaid
     * @param  string  $was  its payment status as last applied
     *
     * @throws RuntimeException when Tutor did not change the order
     */
    private static function vanished($order, array $session, $was)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $said = sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-tutor-lms'),
            $id
        );
        if ($order->payment_status === OrderModel::PAYMENT_PENDING
            && in_array((string) $order->transaction_id, self::sessions($order_id), true)
            && self::step($order_id) !== self::REVERSED_STEP
            && ! self::elsewhere($order_id, $id)) {
            self::set_status($order, OrderModel::ORDER_INCOMPLETE, OrderModel::PAYMENT_UNPAID);
            $said .= ' '.__('The order is unpaid again: the student can pay it from their order list.', 'orboni-for-tutor-lms');
        }
        self::note($order_id, $said);
        self::alert($order_id, 'vanished:'.$id.':'.$was, $said);
    }

    /**
     * Paid in full: Tutor's own payment update, as its gateways' webhooks
     * make it, completes the order and enrols the student.
     *
     * @param  array<string, mixed>  $session
     */
    private static function complete($order, array $session)
    {
        $currency = Orboni_Tutor_Settings::currency();
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = Orboni_Tutor_Settings::minor((float) $order->total_price, $currency);

        // The order costs more than this page asked (its tax recalculated, the store's currency changed).
        if ($asked_in !== $currency || $asked < $due) {
            self::pending($order, $session, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order totals %2$s. Check it before marking the order paid.', 'orboni-for-tutor-lms'),
                Orboni_Tutor_Settings::format_minor($asked, $asked_in),
                Orboni_Tutor_Settings::format_minor($due, $currency)
            ));

            return;
        }

        self::reach($order->id, self::PAYING);
        self::payment_updated($order, $session, OrderModel::PAYMENT_PAID);
        self::grant((int) $order->id, $session);
    }

    /**
     * What is left of a paid order: its line, then the student's enrolments
     * and the earnings Tutor did not save when the order was paid.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when they are still not all there
     */
    private static function grant($order_id, array $session)
    {
        if (self::step($order_id) === self::PAYING) {
            self::note($order_id, self::paid_note($session));
            self::reach($order_id, self::ENROLLING);
        }

        $order = self::get($order_id);
        if (! $order || ! self::granted($order)) {
            self::manage($order_id, OrderModel::ORDER_COMPLETED);
            $order = self::get($order_id);
            if (! $order || ! self::granted($order)) {
                throw new RuntimeException('Tutor LMS did not enrol the student who paid, or did not save the earnings.');
            }
        }

        foreach (self::not_enrolled($order) as $object_id) {
            self::note($order_id, sprintf(
                /* translators: %s: a course's title */
                __('The order is paid, but Tutor LMS does not enrol its student in "%s": it is not published, or its enrolment is closed. Enrol the student by hand, or send the money back from your wallet.', 'orboni-for-tutor-lms'),
                get_the_title($object_id)
            ));
            Orboni_Tutor_Log::error(sprintf('Order %d: paid, but Tutor LMS takes no enrolment in %d.', $order_id, $object_id));
        }

        self::settle($order_id, self::PAID, $session);
        Orboni_Tutor_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $session['id']));
    }

    /**
     * Money that paid the order left the chain: its payment is Pending
     * again, and the enrolments it gave are ended until it is paid again.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when Tutor did not do a step
     */
    private static function take_back($order, array $session)
    {
        $order_id = (int) $order->id;
        if (! in_array(self::step($order_id), [self::REVERSING, self::UNENROLLING], true)) {
            self::reach($order_id, self::REVERSING);
        }
        if ($order->payment_status === OrderModel::PAYMENT_PAID) {
            self::set_status($order, OrderModel::ORDER_PENDING, OrderModel::PAYMENT_PENDING);
        }
        if (self::step($order_id) === self::REVERSING) {
            self::note($order_id, sprintf(
                /* translators: %s: the amount still counted as received, with its currency */
                __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The enrolment is paused until the Orboni dashboard shows it paid again.', 'orboni-for-tutor-lms'),
                self::money($session, 'amount_received')
            ));
            Orboni_Tutor_Log::error(sprintf('Order %d: payment reversed on session %s.', $order_id, $session['id']));
            self::reach($order_id, self::UNENROLLING);
        }

        $order = self::get($order_id);
        if (! $order || self::given($order) || ! self::earned($order)) {
            self::manage($order_id, OrderModel::ORDER_PENDING);
            $order = self::get($order_id);
        }
        // Tutor looks at one enrolment of a student in a course, which may be an older order's.
        foreach ($order ? self::given($order) : [] as $enrolment_id) {
            tutor_utils()->course_enrol_status_change($enrolment_id, 'cancel');
        }
        if (! $order || self::given($order) || ! self::earned($order)) {
            throw new RuntimeException('Tutor LMS did not end the reversed order\'s enrolment, or did not save its earnings.');
        }

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /**
     * Tutor's own step after a payment's change, enrolments and earnings,
     * without its emails and its history line. At most once a request, the
     * step's run by Tutor itself included: Tutor remembers the enrolments it
     * has read until the request ends, and a second run could enrol again.
     */
    private static function manage($order_id, $order_status)
    {
        global $wp_filter;

        if (isset(self::$run[$order_id])) {
            return;
        }
        $hook = $wp_filter['tutor_order_payment_status_changed'] ?? null;
        foreach ($hook instanceof WP_Hook ? $hook->callbacks : [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $handler = is_array($callback['function']) ? $callback['function'][0] : null;
                if ($handler instanceof HooksHandler) {
                    self::ready($order_id);
                    $handler->manage_earnings_and_enrollments($order_status, (int) $order_id);

                    return;
                }
            }
        }
    }

    /**
     * Before Tutor's step runs: it keeps the earnings of every order of the
     * request in one list and would save the earlier ones' again.
     */
    private static function ready($order_id)
    {
        self::$run[(int) $order_id] = true;
        Earnings::get_instance()->earning_data = [];
    }

    /** Whether a paid order's student is enrolled wherever Tutor takes the enrolment, and its earnings are saved. */
    private static function granted($order)
    {
        // Changed by an admin meanwhile: Tutor enrols for a completed order only.
        if ($order->order_status !== OrderModel::ORDER_COMPLETED) {
            return true;
        }
        foreach (self::missing($order) as $object_id) {
            if (self::takes($object_id)) {
                return false;
            }
        }

        return self::earned($order);
    }

    /** @return list<int> the order's courses Tutor takes no enrolment in, and its student has none */
    private static function not_enrolled($order)
    {
        return $order->order_status !== OrderModel::ORDER_COMPLETED ? [] : array_values(array_filter(self::missing($order), static function ($object_id) {
            return ! self::takes($object_id);
        }));
    }

    /** Whether Tutor enrols anyone in the course now, asked as it asks it itself. */
    private static function takes($object_id)
    {
        if (is_callable([CourseModel::class, 'is_course_accessible']) && ! CourseModel::is_course_accessible($object_id)) {
            return false;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor LMS's own.
        $allowed = apply_filters('tutor_allow_course_enrollment', true, $object_id);

        return $allowed && ! is_wp_error($allowed);
    }

    /**
     * The order's courses and bundles its student gets: not a gift, which is
     * somebody else's, nor a plan, whose courses Tutor LMS Pro opens.
     *
     * @return list<int>
     */
    private static function objects($order)
    {
        global $wpdb;

        if ($order->order_type !== OrderModel::TYPE_SINGLE_ORDER || ! get_userdata((int) $order->user_id)) {
            return [];
        }

        $objects = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tutor's own table, read past what Tutor remembers.
        foreach (self::read($wpdb->get_results($wpdb->prepare("SELECT id, item_id FROM {$wpdb->prefix}tutor_order_items WHERE order_id = %d", (int) $order->id))) as $item) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor LMS's own.
            if (! apply_filters('tutor_is_gift_item', false, $item->id)) {
                $objects[] = (int) $item->item_id;
            }
        }

        return $objects;
    }

    /** @return list<int> the order's courses its student is not enrolled in */
    private static function missing($order)
    {
        return array_values(array_filter(self::objects($order), static function ($object_id) use ($order) {
            global $wpdb;

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as the database has it, past what Tutor remembers.
            return ! self::read($wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'tutor_enrolled' AND post_parent = %d AND post_author = %d AND post_status = 'completed' LIMIT 1", $object_id, (int) $order->user_id)));
        }));
    }

    /** @return list<int> the open enrolments this order gave its student */
    private static function given($order)
    {
        global $wpdb;

        $given = [];
        foreach (self::objects($order) as $object_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as the database has it, past what Tutor remembers.
            $given = array_merge($given, self::read($wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_tutor_enrolled_by_order_id' AND m.meta_value = %s WHERE p.post_type = 'tutor_enrolled' AND p.post_parent = %d AND p.post_author = %d AND p.post_status = 'completed'", (string) $order->id, $object_id, (int) $order->user_id))));
        }

        return array_map('intval', $given);
    }

    /** Whether the order's earnings are saved as its status is now; Tutor saves a row for each item. */
    private static function earned($order)
    {
        global $wpdb;

        if (! self::objects($order)) {
            return true;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tutor's own table, as it is now.
        return (bool) self::read($wpdb->get_var($wpdb->prepare("SELECT earning_id FROM {$wpdb->prefix}tutor_earnings WHERE order_id = %d AND order_status = %s LIMIT 1", (int) $order->id, (string) $order->order_status)));
    }

    /**
     * The payment Pending, and a line: no Pay button for the student while
     * money is on its way or with the merchant.
     *
     * @param  array<string, mixed>  $session
     */
    private static function pending($order, array $session, $note)
    {
        if ($order->payment_status !== OrderModel::PAYMENT_PENDING) {
            self::payment_updated($order, $session, OrderModel::PAYMENT_PENDING);
        }
        self::note($order->id, $note);
    }

    /**
     * Tutor's `tutor_order_payment_updated`, the action its own webhook
     * fires: the order's statuses, its transaction and payload, then the
     * student's enrolment and the earnings. Tutor calls the order updated
     * even when the database refused it, so it is read back.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when the order did not change
     */
    private static function payment_updated($order, array $session, $payment_status)
    {
        self::ready($order->id);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor LMS's own action, fired as its gateways' webhooks fire it.
        do_action('tutor_order_payment_updated', (object) [
            'id' => (int) $order->id,
            'payment_status' => $payment_status,
            'transaction_id' => (string) $session['id'],
            'payment_method' => Orboni_Tutor_Settings::ID,
            'payment_payload' => self::payload($session),
            'earnings' => null,
            'fees' => null,
        ]);

        $now = self::get($order->id);
        if (! $now || $now->payment_status !== $payment_status || (string) $now->transaction_id !== (string) $session['id']) {
            throw new RuntimeException('Tutor LMS did not change the order\'s payment status.');
        }
    }

    /**
     * Statuses set directly, for what Tutor's payment update leaves alone: a
     * paid order (it ignores those, so a late failure never unenrols a
     * student) and an order back to unpaid. Tutor hears of it once it is so:
     * it ends enrolments on that, whatever the order is.
     *
     * @throws RuntimeException when the order did not change
     */
    private static function set_status($order, $order_status, $payment_status)
    {
        (new OrderModel)->update_order((int) $order->id, [
            'order_status' => $order_status,
            'payment_status' => $payment_status,
            'updated_at_gmt' => current_time('mysql', true),
        ]);
        $now = self::get($order->id);
        if (! $now || $now->order_status !== $order_status || $now->payment_status !== $payment_status) {
            throw new RuntimeException('Tutor LMS did not change the order\'s statuses.');
        }

        self::ready($order->id);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor LMS's own action, fired as its admin fires it after a status change.
        do_action('tutor_order_payment_status_changed', (int) $order->id, $order->payment_status, $payment_status);
    }

    /**
     * An order that is or was paid: the rest of a step that failed, its
     * money gone or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $event  the webhook's type, when a webhook brought it
     *
     * @throws RuntimeException when Tutor did not do a step
     */
    private static function follow($order, array $session, $event)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;

        // Marked paid by hand, as one does who has seen this money or a payment of another way:
        // its pages are said, never taken as its payment, nor taken back.
        if (self::by_hand($order)) {
            if ($paid_here && $new) {
                $text = sprintf(
                    /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                    __('This order was marked paid by hand, and Orboni shows its payment page %1$s paid: %2$s received. Check whether the student also paid another way before sending anything back.', 'orboni-for-tutor-lms'),
                    $id,
                    self::money($session, 'amount_received')
                );
                self::note($order_id, $text);
                self::set_state($order_id, $session);
                self::alert($order_id, 'by_hand:'.$id, $text);
            } elseif ($new) {
                self::money_elsewhere($order, $session, true);
            }

            return;
        }

        // Another of the order's sessions paid too, or it was paid another way.
        if ((string) $order->transaction_id !== $id) {
            if ($paid_here && $new) {
                $text = sprintf(
                    /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                    __('This order was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the student from your wallet.', 'orboni-for-tutor-lms'),
                    $id,
                    self::money($session, 'amount_received')
                );
                self::note($order_id, $text);
                self::set_state($order_id, $session);
                Orboni_Tutor_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $id));
                self::alert($order_id, 'paid_twice:'.$id, $text);
            } elseif ($new) {
                self::money_elsewhere($order, $session);
            }

            return;
        }

        $step = self::step($order_id);
        $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');

        if (in_array($order->payment_status, [OrderModel::PAYMENT_REFUNDED, OrderModel::PAYMENT_PARTIALLY_REFUNDED], true)
            || in_array($order->order_status, [OrderModel::ORDER_CANCELLED, OrderModel::ORDER_TRASH], true)) {
            // Cancelled or refunded by an admin: left so, but said, before anyone sends back what never came.
            if ($left && $new) {
                self::note($order_id, sprintf(
                    /* translators: %s: the amount still counted as received, with its currency */
                    __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was left as it is.', 'orboni-for-tutor-lms'),
                    self::money($session, 'amount_received')
                ));
                self::set_state($order_id, $session);
                Orboni_Tutor_Log::error(sprintf('Order %d: payment reversed on session %s, the order left as it is.', $order_id, $id));
            }
        } elseif ($paid_here) {
            if (! in_array($step, ['', self::PAID], true)) {
                self::grant($order_id, $session);
            }
        } elseif (in_array($step, [self::REVERSING, self::UNENROLLING], true) || ($left && $step !== self::REVERSED_STEP)) {
            self::take_back($order, $session);
        }

        if ($event === self::EXTRA) {
            $text = sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the student asks.', 'orboni-for-tutor-lms'),
                self::money($session, 'amount_received')
            );
            self::note($order_id, $text);
            self::alert($order_id, 'extra:'.$id, $text);
        }
    }

    /**
     * Money held for review, or part of a payment, on another page of an
     * order that is paid already (by another of its pages, another way or by
     * hand): a line once a page and kind, and one email. Money on its way
     * there is a line, with no email, and its state is kept: once it arrives
     * it is said again ("paid as well", with an email), and so it is if it
     * never does. An order marked paid by hand may have been marked so for
     * this very money: it is not called extra then. Money said so, and then
     * gone, is said again, with one email.
     *
     * @param  object  $order  the order's row
     * @param  array<string, mixed>  $session
     * @param  bool  $by_hand  the order was marked paid by hand ({@see by_hand()})
     */
    private static function money_elsewhere($order, array $session, $by_hand = false)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $was = (explode(':', (string) (self::states($order_id)[$id] ?? '')) + ['', ''])[1];

        // That money gone (it left the chain, or never confirmed): said, as it was said when it came. On an
        // order marked paid by hand, money that was on its way too, which may be what it was marked paid for.
        if ($payment === 'unpaid' && in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            $text = sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-tutor-lms'),
                $id
            ).' '.($by_hand
                ? __('This order was marked paid by hand: check that it was paid another way.', 'orboni-for-tutor-lms')
                : __('Nothing is to be sent back for it.', 'orboni-for-tutor-lms'));
            self::note($order_id, $text);
            Orboni_Tutor_Log::error(sprintf('Order %d: the money on session %s (%s) of an order paid already is gone.', $order_id, $id, $was));
            // An email when money had arrived, or on an order marked paid by hand, which may have been marked so for it;
            // money only on its way to a page of an order paid otherwise asked for nothing.
            if ($was !== 'processing' || $by_hand) {
                self::alert($order_id, 'vanished:'.$id.':'.$was, $text);
            }
            self::set_state($order_id, $session);

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }

        // Part paid while open, then when the page closed: the same to do, said once.
        if ($was !== $payment) {
            if ($payment === 'processing') {
                // Nothing to do yet: said, and kept, so that its arrival or its loss is said too.
                if ($by_hand) {
                    /* translators: %s: Orboni checkout session id */
                    $text = __('A payment is on its way to Orboni payment page %s of this order, which was marked paid by hand. Once it is final, or if it never arrives within two weeks of that page\'s end, a line here says so.', 'orboni-for-tutor-lms');
                } else {
                    /* translators: %s: Orboni checkout session id */
                    $text = __('A payment is on its way to Orboni payment page %s of this order, which is paid already. It does not pay this order: once it is final, or if it never arrives within two weeks of that page\'s end, a line here says so.', 'orboni-for-tutor-lms');
                }
                self::note($order_id, sprintf($text, $id));
                self::set_state($order_id, $session);

                return;
            }
            if ($payment === 'held') {
                $kind = 'held';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is paid already: %2$s, held for your review in the Orboni dashboard. Decide there, and send it back to the student from your wallet if they paid twice.', 'orboni-for-tutor-lms'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } elseif ($by_hand) {
                $kind = 'part_by_hand';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which was marked paid by hand: %2$s of %3$s. Check whether the student also paid another way before sending anything back.', 'orboni-for-tutor-lms'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $kind = 'part';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is paid already: %2$s of %3$s. It does not pay this order: send it back to the student from your wallet.', 'orboni-for-tutor-lms'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($order_id, $text);
            Orboni_Tutor_Log::error(sprintf('Order %d: money %s on session %s of an order paid already.', $order_id, $payment, $id));
            self::alert($order_id, 'elsewhere:'.$id.':'.$kind, $text);
        }
        self::set_state($order_id, $session);
    }

    /**
     * Paid (or refunded, or cancelled while paid), but not by this plugin:
     * marked paid by hand in Tutor's admin, the order's method still
     * Orboni's.
     *
     * - No transaction: this plugin never paid it, as `payment_updated()`
     *   writes the transaction with the paid status. A step `paying` left by
     *   a try Tutor refused is over then, and is emptied, so the order is no
     *   longer said to be on its way.
     * - A transaction naming one of its pages, with no step: Tutor keeps the
     *   page an earlier Pending wrote there, and neither its Mark as paid nor
     *   this plugin's way back to unpaid empties it. That page had not paid
     *   it: as last applied here, it is not complete and paid. A page this
     *   plugin kept no state of (an order of before 1.0.2) is taken as the
     *   one that paid it.
     *
     * The verdict is kept ({@see META_BY_HAND}) while the order has no step:
     * once that page's own payment is said, its state is complete and paid,
     * and a reversal of it must not take back an order paid by hand. A step
     * means this plugin pays it, or takes it back, itself.
     *
     * @param  object  $order  the order's row
     *
     * @throws RuntimeException when the step could not be read or emptied
     */
    private static function by_hand($order)
    {
        if ($order->payment_method !== Orboni_Tutor_Settings::ID) {
            return false;
        }
        $order_id = (int) $order->id;
        $paid_by = (string) $order->transaction_id;
        $step = self::step($order_id);
        if ($paid_by === '') {
            if ($step === self::PAYING) {
                self::reach($order_id, '');
            }

            return true;
        }
        if ($step !== '') {
            return false;
        }
        if ((string) self::meta($order_id, self::META_BY_HAND) === '1') {
            return true;
        }
        $states = self::states($order_id);
        if (in_array($paid_by, self::sessions($order_id), true) && isset($states[$paid_by]) && $states[$paid_by] !== 'complete:paid') {
            self::set_meta($order_id, self::META_BY_HAND, '1');

            return true;
        }

        return false;
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-tutor-lms') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-tutor-lms') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-tutor-lms'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::CHAIN_NAMES[(string) ($payment['chain'] ?? '')] ?? ucfirst((string) ($payment['chain'] ?? '')),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-tutor-lms'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /**
     * What Tutor keeps as the order's payment payload: the session's state,
     * never the buyer's address or anything secret.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payload(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return (string) wp_json_encode(array_filter([
            'session' => (string) ($session['id'] ?? ''),
            'status' => (string) ($session['status'] ?? ''),
            'payment_status' => (string) ($session['payment_status'] ?? ''),
            'amount_received' => isset($session['amount_received']) ? (string) $session['amount_received'] : null,
            'currency' => (string) ($session['currency'] ?? ''),
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'chain' => isset($payment['chain']) ? (string) $payment['chain'] : null,
            'livemode' => ! empty($session['livemode']),
        ], static function ($value) {
            return $value !== null && $value !== '';
        }));
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_Tutor_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
