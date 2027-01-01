<?php
declare(strict_types=1);

defined('ABSPATH') || exit;

/** Terminal applications, approval, and local personal mail with the sysop. */
final class CM_FIDO_Terminal_Callers
{
    public const OPTION = 'cm_fido_terminal_applications';
    public const PASSWORD_MIN_OPTION = 'cm_fido_terminal_password_minimum';
    private const PASSWORD_MIN_DEFAULT = 8;
    private const PASSWORD_MAX = 72;
    private const FORM = 'cm_fido_terminal_application';
    private static ?bool $workerEnabled = null;
    private static ?int $workerPasswordMinimum = null;
    private const RATE_LIMITED = 'Too many application attempts. Try again later.';

    public static function init(): void
    {
        foreach (['admin_post_', 'admin_post_nopriv_'] as $prefix) {
            add_action($prefix . self::FORM, [self::class, 'application']);
        }
        add_action('admin_post_cm_fido_contact_sysop', [self::class, 'contactSysop']);
        add_action('admin_post_cm_fido_edit_caller', [self::class, 'editCaller']);
        add_action('admin_post_cm_fido_terminal_review', [self::class, 'review']);
    }

    public static function enabled(): bool
    {
        return self::$workerEnabled ?? (bool) get_option(self::OPTION, false);
    }

    public static function useWorkerSetting(bool $enabled, $minimum): void
    {
        self::$workerEnabled = $enabled;
        self::$workerPasswordMinimum = self::parsePasswordMinimum($minimum) ?? self::PASSWORD_MIN_DEFAULT;
    }

    private static function parsePasswordMinimum($value): ?int
    {
        $minimum = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 3, 'max_range' => self::PASSWORD_MAX]]);
        return $minimum === false ? null : $minimum;
    }

    public static function passwordMinimum(): int
    {
        return self::$workerPasswordMinimum
            ?? self::parsePasswordMinimum(get_option(self::PASSWORD_MIN_OPTION))
            ?? self::PASSWORD_MIN_DEFAULT;
    }

    public static function passwordError(string $value, ?string $confirmation = null): string
    {
        $minimum = self::passwordMinimum();
        $errors = [];
        if (strlen($value) < $minimum) {
            $errors[] = "Password too short. Use at least $minimum characters.";
        } elseif (strlen($value) > self::PASSWORD_MAX) {
            $errors[] = 'Password too long. Use at most ' . self::PASSWORD_MAX . ' characters.';
        }
        if (preg_match('/\s/', $value)) {
            $errors[] = 'Remove spaces and other whitespace.';
        }
        if (preg_match('/[^A-Za-z0-9\s]/', $value)) {
            $errors[] = 'Remove special characters. Only A-Z, a-z and 0-9 are allowed.';
        }
        if (!preg_match('/[A-Z]/', $value)) {
            $errors[] = 'Add an uppercase letter (A-Z).';
        }
        if (!preg_match('/[a-z]/', $value)) {
            $errors[] = 'Add a lowercase letter (a-z).';
        }
        if (!preg_match('/[0-9]/', $value)) {
            $errors[] = 'Add a digit (0-9).';
        }
        if ($confirmation !== null && !hash_equals($value, $confirmation)) {
            $errors[] = 'The new password and confirmation do not match.';
        }
        return implode("\n", $errors);
    }

    public static function passwordLabel(): string
    {
        return sprintf('New password (%d-%d characters, uppercase, lowercase, and number only)',
            self::passwordMinimum(), self::PASSWORD_MAX);
    }

    public static function url(): string
    {
        return add_query_arg('action', self::FORM, set_url_scheme(admin_url('admin-post.php'), 'https'));
    }

    public static function mailTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'cm_fido_terminal_caller_mail';
    }

    public static function byLogin(string $login): ?object
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE caller_login=%s LIMIT 1', CM_FIDO_BPQ_Import::users_table(), strtolower($login)));
    }

    public static function forWordPress(int $userId): ?object
    {
        global $wpdb;
        if ($userId <= 0) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT * FROM %i WHERE wordpress_user_id=%d LIMIT 1', CM_FIDO_BPQ_Import::users_table(), $userId
        ));
    }

    /** BBS verification is independent of the login method and packet callsign. */
    public static function verified(int $userId, int $packetId = 0): bool
    {
        if ($userId > 0 && !user_can($userId, 'read')) {
            return false;
        }
        if ($userId && class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::native($userId)) return true;
        $identity = $userId > 0 ? self::forWordPress($userId) : null;
        if (!$identity && $userId === 0 && $packetId > 0) {
            $identity = CM_FIDO_BPQ_Import::identity_by_id($packetId);
        }
        if ($identity) {
            return !empty($identity->approved) && ((int) $identity->source_flags & 1) === 0
                && in_array($identity->caller_state, ['', 'approved'], true);
        }
        return $userId > 0 && (user_can($userId, 'manage_options')
            || CM_FIDO_Packet_Users::has_approved_profile($userId)
            || (class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::inheritsWebApproval($userId)));
    }

    /** Only after an authenticated terminal connection. Reuse the SYSOP mailbox and approval queue. */
    public static function connectWordPress(int $userId): ?object
    {
        if (CM_FIDO_Accounts::webAccess($userId)==='blocked') return null;
        $row=self::webMailbox($userId);
        return self::active($row) && (int)$row->wordpress_user_id===$userId ? $row : null;
    }

    private static function webMailbox(int $userId): ?object
    {
        $identity = self::forWordPress($userId);
        $user = get_userdata($userId);
        $approved=!$identity && class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::inheritsWebApproval($userId);
        if ($identity || !$user || (!$approved && self::verified($userId))) {
            return $identity;
        }
        global $wpdb;
        $now = current_time('mysql', true);
        // The unique WordPress user key also makes concurrent first visits safe.
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
            "INSERT INTO %i (wordpress_user_id, caller_state, callsign, callsign_key, full_name,
                 caller_email, approved, source_flags, imported_at, updated_at)
             VALUES (%d, %s, '', %s, %s, %s, %d, %d, %s, %s)
             ON DUPLICATE KEY UPDATE id=id",
            CM_FIDO_BPQ_Import::users_table(), $userId, $approved?'approved':'pending', 'WEB:' . $userId,
            wp_check_invalid_utf8(substr($user->display_name, 0, 128), true), $user->user_email, (int)$approved, $approved?0x40000:0, $now, $now
        ));
        return self::forWordPress($userId);
    }

    public static function renderWebContact(): void
    {
        $identity = self::webMailbox(get_current_user_id());
        if (!self::active($identity)) {
            echo '<p>' . esc_html__('Local SYSOP mail is unavailable.', 'anything-goes-bbs') . '</p>';
            return;
        }
        global $wpdb;
        $messages = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current plugin table state shared by web and long-running workers.
            'SELECT id,from_sysop,subject,body,created_at FROM %i WHERE caller_id=%d ORDER BY id DESC LIMIT 30',
            self::mailTable(), (int) $identity->id
        ));
        echo '<section class="cm-fido-compose-context"><h2>' . esc_html__('Contact Sysop', 'anything-goes-bbs') . '</h2>';
        $notice = get_transient('cm_fido_sysop_contact_' . get_current_user_id());
        if (is_string($notice) && $notice !== '') {
            delete_transient('cm_fido_sysop_contact_' . get_current_user_id());
            echo '<p role="status">' . esc_html($notice) . '</p>';
        }
        if ($messages) {
            $columns = [__('From', 'anything-goes-bbs'), __('Subject', 'anything-goes-bbs'),
                __('Message', 'anything-goes-bbs'), __('Date (UTC)', 'anything-goes-bbs')];
            CM_FIDO_Page_Layout::open_list(__('Contact Sysop', 'anything-goes-bbs'), 'sysop-mail', $columns);
            foreach ($messages as $message) {
                if ($message->from_sysop) self::markMailRead((int)$identity->id,(int)$message->id);
                CM_FIDO_Page_Layout::list_row($columns, [
                    $message->from_sysop ? 'SYSOP' : __('You', 'anything-goes-bbs'),
                    $message->subject, $message->body, $message->created_at,
                ]);
            }
            CM_FIDO_Page_Layout::close_list();
        }
        echo '<form class="cm-fido-compose-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('cm_fido_contact_sysop');
        echo '<input type="hidden" name="action" value="cm_fido_contact_sysop">';
        echo '<label>' . esc_html__('Subject', 'anything-goes-bbs') . '<input name="subject" maxlength="255" required></label>';
        echo '<label>' . esc_html__('Message', 'anything-goes-bbs') . '<textarea name="body" rows="8" maxlength="16000" required></textarea></label>';
        echo '<button class="cm-fido-mail-button cm-fido-mail-primary" type="submit">' . esc_html__('Send private message to SYSOP', 'anything-goes-bbs') . '</button>';
        echo '</form></section>';
    }

    public static function contactSysop(): void
    {
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        check_admin_referer('cm_fido_contact_sysop');
        $userId = get_current_user_id();
        $identity = self::webMailbox($userId);
        $result = self::active($identity)
            ? self::submitMail((int) $identity->id, self::posted($_POST['subject'] ?? null), self::posted($_POST['body'] ?? null)) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The scalar helper unslashes the fields and submitMail validates and normalizes the plain-text message.
            : __('Local SYSOP mail is unavailable.', 'anything-goes-bbs');
        set_transient('cm_fido_sysop_contact_' . $userId, $result, MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg('contact_sysop', '1', CM_FIDO_BBS_URL::url()));
        exit;
    }

    public static function active(?object $identity): bool
    {
        return $identity !== null && in_array($identity->caller_state ?? '', ['pending', 'approved'], true)
            && ((int) $identity->source_flags & 1) === 0
            && ((int) $identity->approved === (int) ($identity->caller_state === 'approved'));
    }

    private static function posted(mixed $value): string
    {
        return is_string($value) ? wp_unslash($value) : '';
    }

    private static function availableCall(string $call, int $caller = 0): bool
    {
        if ($call === '') {
            return true;
        }
        $identity = CM_FIDO_BPQ_Import::find_identity($call);
        if ($identity && (int) $identity->id !== $caller) {
            return false;
        }
        $mapping = CM_FIDO_Packet_Users::resolve_personal_recipient($call);
        return (int) ($mapping['user_id'] ?? 0) === 0;
    }

    public static function application(): void
    {
        if (!self::enabled() || !is_ssl()) {
            wp_die('Terminal applications require an enabled HTTPS form.', '', ['response' => 403]);
        }
        nocache_headers();
        $notice = '';
        $submitted = false;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            check_admin_referer(self::FORM);
            $fields = [];
            foreach (self::applicationFields() as $field => $label) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- posted unslashes scalar fields, and the receiving handler validates their values.
                $fields[$field] = self::posted($_POST[$field] ?? null);
            }
            $notice = self::submitApplication($fields, sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? 'unknown')));
            if ($notice === self::RATE_LIMITED) {
                wp_die(esc_html($notice), '', ['response' => 429]);
            }
            $submitted = $notice === '';
        }
        CM_FIDO_Page_Layout::header();
        echo '<main class="cm-fido-packet-home"><h1>Terminal account application</h1>';
        if ($submitted) {
            echo '<p>Application saved. Sign into the terminal with the username and password you chose. While pending you can read enabled message areas and your own mail, and send local personal mail to SYSOP.</p>';
        } else {
            if ($notice !== '') {
                echo '<p>' . esc_html($notice) . '</p>';
            }
            echo '<form method="post" action="' . esc_url(self::url()) . '">';
            wp_nonce_field(self::FORM);
            foreach ([
                ['full_name', 'Full name', 'text', 128, true],
                ['login', 'Username or email address', 'text', 254, true],
                ['password', self::passwordLabel(), 'password', self::PASSWORD_MAX, true],
                ['email', 'Email (optional)', 'email', 254, false],
                ['postal_code', 'ZIP / postal code', 'text', 32, true],
                ['qth', 'QTH / location', 'text', 128, true],
                ['callsign', 'Callsign (optional)', 'text', 6, false],
                ['home_bbs', 'Home BBS (optional)', 'text', 128, false],
            ] as [$name, $label, $type, $length, $required]) {
                echo '<p><label>' . esc_html($label) . '<br><input name="' . esc_attr($name)
                    . '" type="' . esc_attr($type) . '" maxlength="' . esc_attr((string) $length) . '"'
                    . ($required ? ' required' : '') . ($type === 'password' ? ' autocomplete="new-password" minlength="' . esc_attr((string) self::passwordMinimum())
                        . '" pattern="(?=.*[A-Z])(?=.*[a-z])(?=.*[0-9])[A-Za-z0-9]+"' : '')
                    . '></label></p>';
            }
            echo '<button type="submit">Submit application</button></form>';
        }
        echo '</main>';
        CM_FIDO_Page_Layout::footer();
        exit;
    }

    public static function applicationFields(): array
    {
        return [
            'full_name' => 'Full name',
            'login' => 'Username (3-32 characters) or email address',
            'email' => 'Email (optional, Enter to skip)',
            'postal_code' => 'ZIP / postal code',
            'qth' => 'QTH / location',
            'callsign' => 'Callsign (optional, Enter to skip)',
            'home_bbs' => 'Home BBS (optional, Enter to skip)',
            'password' => self::passwordLabel(),
        ];
    }

    public static function applicationField(string $field, string $value): ?string
    {
        $value = match ($field) {
            'full_name', 'postal_code', 'qth' => sanitize_text_field($value),
            'login' => strtolower(trim($value)),
            'callsign', 'home_bbs' => strtoupper(trim($value)),
            'email' => trim($value),
            default => $value,
        };
        $valid = match ($field) {
            'full_name' => $value !== '' && strlen($value) <= 128 && !preg_match('/^(sysop|areafix)$/iD', $value),
            'login' => (strlen($value) <= 254 && is_email($value))
                || (preg_match('/^[a-z0-9][a-z0-9_.-]{2,31}$/D', $value)
                    && !in_array($value, ['new', 'sysop', 'areafix', 'forgot', 'reset'], true)),
            'password' => self::passwordError($value) === '',
            'email' => $value === '' || (strlen($value) <= 254 && is_email($value)),
            'postal_code' => $value !== '' && strlen($value) <= 32,
            'qth' => $value !== '' && strlen($value) <= 128,
            'callsign' => $value === '' || preg_match('/^(?=.*[A-Z])(?=.*[0-9])[A-Z0-9]{3,6}$/D', $value),
            'home_bbs' => $value === '' || preg_match('/^[A-Z0-9.#-]{1,128}$/D', $value),
            default => false,
        };
        return $valid ? $value : null;
    }

    public static function submitApplication(array $fields, string $endpoint): string
    {
        if (!self::enabled()) {
            return 'Terminal applications are unavailable.';
        }
        $key = 'cm_fido_caller_apply_' . hash('sha256', $endpoint !== '' ? $endpoint : 'unknown');
        $attempts = (int) get_transient($key);
        if ($attempts >= 8) {
            return self::RATE_LIMITED;
        }
        set_transient($key, $attempts + 1, HOUR_IN_SECONDS);
        return self::createApplication($fields);
    }

    private static function callerKey(string $login): string
    {
        // Keep email addresses out of the public callsign namespace and within its 128-byte key.
        return str_contains($login, '@') ? 'EMAIL:' . hash('sha256', strtolower($login)) : 'CALLER:' . strtoupper($login);
    }

    private static function createApplication(array $fields): string
    {
        global $wpdb;
        $data = [];
        foreach (self::applicationFields() as $field => $label) {
            $value = self::applicationField($field, (string) ($fields[$field] ?? ''));
            if ($value === null) {
                return 'Check the fields and try again. Invalid entry for ' . $label . '.';
            }
            $data[$field] = $value;
        }
        $login = $data['login'];
        $call = $data['callsign'];
        if (get_user_by('login', $login) || (is_email($login) && get_user_by('email', $login)) || CM_FIDO_BPQ_Import::find_identity($login) || !self::availableCall($call)) {
            return 'Unable to register those details. Choose another username or contact the sysop.';
        }
        $now = current_time('mysql', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        $saved = $wpdb->insert(CM_FIDO_BPQ_Import::users_table(), [
            'caller_login' => $login, 'caller_state' => 'pending', 'caller_password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
            'caller_email' => $data['email'], 'caller_qth' => $data['qth'], 'caller_requested_call' => $call,
            'callsign' => '', 'callsign_key' => self::callerKey($login), 'full_name' => $data['full_name'],
            'postal_code' => $data['postal_code'], 'home_bbs' => $data['home_bbs'], 'source_flags' => 0x40000, 'approved' => 0,
            'imported_at' => $now, 'updated_at' => $now,
        ]);
        if ($saved===1 && class_exists(CM_FIDO_Accounts::class)) CM_FIDO_Accounts::registered((int)$wpdb->insert_id);
        return $saved === 1 ? '' : 'Unable to register those details. Choose another username or contact the sysop.';
    }

    public static function mail(int $id, int $number = 0, bool $oldest = false, int $first = 1, int $last = PHP_INT_MAX, bool $unread = false)
    {
        global $wpdb;
        if (!self::active(CM_FIDO_BPQ_Import::identity_by_id($id))) {
            return $number > 0 ? null : [];
        }
        $table = self::mailTable();
        if ($number > 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT subject,body,created_at FROM %i WHERE caller_id=%d AND id=%d AND from_sysop=1", $table, $id, $number));
            if ($row) self::markMailRead($id,$number);
            return $row;
        }
        $order = $oldest ? 'ASC' : 'DESC';
        $filter = $unread ? ' AND read_at IS NULL' : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        return $wpdb->get_results($wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Sort direction is selected from fixed ASC and DESC values.
            "SELECT id,subject,'SYSOP' AS from_field,created_at AS sent_at,read_at IS NULL AS unread FROM %i WHERE caller_id=%d AND from_sysop=1$filter
             AND id BETWEEN %d AND %d ORDER BY id $order LIMIT 50", $table, $id, $first, $last));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public static function markMailRead(int $caller,int $id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mark only this caller’s matching unread delivery as read.
        $wpdb->query($wpdb->prepare('UPDATE %i SET read_at=%s WHERE caller_id=%d AND id=%d AND from_sysop=1 AND read_at IS NULL',
            self::mailTable(),current_time('mysql',true),$caller,$id));
    }

    public static function submitMail(int $id, string $subject, string $body, int $sysop = 0): string
    {
        global $wpdb;
        $caller = CM_FIDO_BPQ_Import::identity_by_id($id);
        if (!self::active($caller) || ($sysop > 0 && !user_can($sysop, 'manage_options'))) {
            return 'Personal mail is unavailable.';
        }
        $subject = sanitize_text_field($subject);
        $body = trim($body);
        if ($subject === '' || strlen($subject) > 255 || $body === '' || strlen($body) > 16000
            || !preg_match('//u', $body) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $body)) {
            return 'Enter a valid subject and message.';
        }
        $table = self::mailTable();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        if ($sysop === 0 && (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE caller_id=%d AND from_sysop=0 AND created_at >= %s",
            $table, $id, gmdate('Y-m-d H:i:s', time() - 3600))) >= 5) {
            return 'Please wait before sending another message to the sysop.';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the plugin record directly through wpdb so other processes see the change.
        return $wpdb->insert($table, [
            'caller_id' => $id, 'from_sysop' => $sysop > 0 ? 1 : 0, 'sysop_id' => $sysop,
            'subject' => $subject, 'body' => $body, 'created_at' => current_time('mysql', true),
        ]) === 1 ? 'Local personal mail saved.' : 'Could not save personal mail.';
    }

    public static function renderSettings(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $action = admin_url('admin-post.php');
        echo '<h2>' . esc_html__('First-time callers', 'anything-goes-bbs') . '</h2>';
        echo '<form method="post" action="' . esc_url($action) . '">';
        wp_nonce_field('cm_fido_terminal_review');
        echo '<input type="hidden" name="action" value="cm_fido_terminal_review">';
        echo '<label><input type="checkbox" name="enabled" value="1"' . checked(self::enabled(), true, false)
            . '> Allow terminal applications</label> ';
        echo '<p><label>Minimum password length <input type="number" name="password_minimum" min="3" max="'
            . esc_attr((string) self::PASSWORD_MAX) . '" value="' . esc_attr((string) self::passwordMinimum()) . '" required></label></p>';
        echo '<p>This minimum applies to new callers, password changes, recovery, sharing and web account activation through the BBS.</p><p>New caller passwords use letters and numbers only, with at least one uppercase letter, one lowercase letter, and one number.</p>';
        submit_button('Save', 'secondary', 'operation_settings', false);
        echo '</form>';
    }

    /** Use the existing identity and flags, never a fabricated WordPress user ID. */
    public static function packetSender(int $id): ?array
    {
        $row = $id > 0 ? CM_FIDO_BPQ_Import::identity_by_id($id) : null;
        if (!$row || !self::verified(0, $id) || $row->wordpress_user_id
            || empty($row->callsign) || !self::availableCall($row->callsign, $id)) return null;
        $profile = (object) CM_FIDO_BPQ_Import::profile_flags((int)$row->source_flags);
        $profile->callsign = $row->callsign;
        $profile->approval_status = 'approved';
        return ['profile'=>$profile, 'callsign'=>$row->callsign];
    }

    public static function changePassword(int $id, string $current, string $new): bool
    {
        global $wpdb;
        $row = CM_FIDO_BPQ_Import::identity_by_id($id);
        if (!self::active($row) || empty($row->caller_login) || !self::applicationField('password', $new)
            || strlen($current) > self::PASSWORD_MAX || !password_verify($current, $row->caller_password_hash)) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use committed caller records for edits and directory placement.
        return 1 === $wpdb->update(CM_FIDO_BPQ_Import::users_table(), [
            'caller_password_hash'=>password_hash($new, PASSWORD_DEFAULT), 'updated_at'=>current_time('mysql', true),
        ], ['id'=>$id, 'caller_password_hash'=>$row->caller_password_hash, 'caller_state'=>$row->caller_state]);
    }

    private const PROFILE = [
        'full_name' => ['full_name','Full name',128],
        'email' => ['caller_email','Email',254],
        'qth' => ['caller_qth','QTH / location',128],
        'postal_code' => ['postal_code','ZIP / postal code',32],
        'callsign' => ['callsign','Callsign',6],
        'home_bbs' => ['home_bbs','Home BBS',128],
        'qra' => ['qra','QRA / locator',16],
    ];

    private static function editorNonce(object $row): string
    {
        // Invalidate a stale editor if another operator or the caller changed this record.
        return 'cm_fido_edit_caller_' . $row->id . '_' . hash('sha256', serialize((array) $row));
    }

    private static function identityCard(object $row): void
    {
        $id = (int) $row->id;
        $flags = CM_FIDO_BPQ_Import::profile_flags((int) $row->source_flags);
        echo '<section class="postbox" style="padding:1rem"><h3>Packet identity #' . esc_html((string)$id) . ' · '
            . esc_html($row->callsign ?: $row->caller_login) . '</h3>';
        echo '<p>' . esc_html(implode(' · ', [
            $row->full_name, $row->wordpress_user_id ? 'WordPress #' . $row->wordpress_user_id : 'Terminal only',
            $flags['excluded'] ? 'Excluded' : 'Approved',
            $flags['permit_email'] ? 'Permit Email enabled' : 'Permit Email disabled',
            $flags['allow_sending_bulls'] ? 'Bulletin posting enabled' : 'Bulletin posting disabled',
        ])) . '</p>';
        echo '<details><summary class="button button-secondary">Edit User</summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::editorNonce($row), 'caller_nonce_' . $id, false);
        echo '<input type="hidden" name="action" value="cm_fido_edit_caller"><input type="hidden" name="caller" value="' . esc_attr((string)$id) . '">';
        echo '<p>Terminal login <strong>' . esc_html($row->caller_login) . '</strong></p>';
        foreach (self::PROFILE as $field => [$column,$label,$max]) {
            echo '<p><label>' . esc_html($label) . ' <input class="regular-text" name="' . esc_attr($field)
                . '" maxlength="' . esc_attr((string)$max) . '" value="' . esc_attr((string)$row->$column)
                . '"' . (in_array($field, ['full_name','qth','postal_code'], true) ? ' required' : '') . '></label></p>';
        }
        echo '<p>An approved callsign receives Packet Personal Mail here. Permit Email enables sending and replying with SP and SRP and Allow sending bulletins enables SB. Linked packet profiles govern their own packet privileges. SYSOP flags do not grant WordPress administrator access.</p>';
        echo '<table class="form-table" role="presentation"><tbody>';
        CM_FIDO_BPQ_Import::render_imported_flags($row->source_flags, 'caller-' . $id);
        echo '</tbody></table>';
        if (!class_exists(CM_FIDO_Accounts::class) || !CM_FIDO_Accounts::shared($row)) {
            echo '<h4>Reset terminal password</h4><p>Leave both fields blank to keep the password. The old password cannot be displayed. Callers can use PASSWD at the Node prompt. WordPress credentials are separate.</p>';
            foreach (['replacement'=>self::passwordLabel(), 'confirmation'=>'Confirm new password'] as $name=>$label) {
                echo '<p><label>' . esc_html($label) . ' <input type="password" autocomplete="new-password" maxlength="72" name="' . esc_attr($name) . '"></label></p>';
            }
        }
        echo '<button type="submit" name="save_caller" value="1" class="button button-primary">Save User</button></form></details></section>';
    }

    /** Approval moves a caller behind all pending records, sometimes to another page. */
    private static function returnToCard(int $id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use committed caller records for edits and directory placement.
        $before = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE caller_state<>'' AND (caller_state='pending' OR id>%d)",
            CM_FIDO_BPQ_Import::users_table(), $id
        ));
        wp_safe_redirect(add_query_arg(['page'=>'cm-fido-packet-users','caller_page'=>1 + intdiv($before,25),'saved_caller'=>$id],
            admin_url('admin.php')) . '#caller-' . $id);
        exit;
    }

    public static function editCaller(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact HTTP method comparison only.
        if (!current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Sysop access required.', '', ['response'=>403]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- posted unslashes scalar input before absint.
        $id = absint(self::posted($_POST['caller'] ?? null));
        $row = CM_FIDO_BPQ_Import::identity_by_id($id);
        if (!$row || !$row->caller_login || $row->caller_state !== 'approved' || !$row->approved) {
            wp_die('Approved terminal caller required.', '', ['response'=>404]);
        }
        check_admin_referer(self::editorNonce($row), 'caller_nonce_' . $id);
        $changes = [];
        foreach (self::PROFILE as $field => [$column,$label,$max]) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- posted unslashes before field-specific validation below.
            $input = self::posted($_POST[$field] ?? null);
            $value = $field === 'qra' ? strtoupper(sanitize_text_field($input)) : self::applicationField($field, $input);
            if (!isset($_POST[$field]) || $value === null || strlen($value) > $max) {
                wp_die(esc_html('Check ' . $label . '.'), '', ['response'=>400,'back_link'=>true]);
            }
            $changes[$column] = $value;
        }
        $call = $changes['callsign'];
        if ($call !== $row->callsign) {
            $other = $call !== '' ? self::byLogin($call) : null;
            if (($other && (int)$other->id !== $id) || !self::availableCall($call, $id)
                || ($row->wordpress_user_id && CM_FIDO_Packet_Users::approved_sender_for_user((int)$row->wordpress_user_id))) {
                wp_die('Check callsign ownership and linked packet profiles.', '', ['response'=>400,'back_link'=>true]);
            }
        }
        $changes['callsign_key'] = $call ?: self::callerKey($row->caller_login);
        $changes['caller_requested_call'] = $call;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- posted unslashes the SSID before strict decimal validation.
        $ssid = self::posted($_POST['bpq_aprs_ssid'] ?? null);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- editedFlags reads only the known flag keys.
        $flags = wp_unslash($_POST['bpq_flags'] ?? []);
        if (empty($_POST['save_caller']) || empty($_POST['edit_bpq_flags']) || !is_array($flags)
            || !preg_match('/^(?:[0-9]|1[0-5])$/D', $ssid)) {
            wp_die('Check packet flags and APRS SSID.', '', ['response'=>400,'back_link'=>true]);
        }
        $changes['source_flags'] = CM_FIDO_BPQ_Import::editedFlags($row->source_flags, $flags, (int)$ssid);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- posted unslashes the password before passwordError validation. Preserve exact bytes.
        $password = self::posted($_POST['replacement'] ?? null);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compare the exact unslashed confirmation before validating the password.
        if ($password !== self::posted($_POST['confirmation'] ?? null) || ($password !== '' && !self::applicationField('password', $password))) {
            wp_die(esc_html(self::passwordLabel() . '. Enter the same password twice.'), '', ['response'=>400,'back_link'=>true]);
        }
        if ($password!=='' && class_exists(CM_FIDO_Accounts::class) && CM_FIDO_Accounts::shared($row)) {
            wp_die('Use a recovery code for shared credentials.','',['response'=>400,'back_link'=>true]);
        }
        if ($password !== '') $changes['caller_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $changes['updated_at'] = current_time('mysql', true);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use committed caller records for edits and directory placement.
        $saved = $wpdb->update(CM_FIDO_BPQ_Import::users_table(), $changes, [
            'id'=>$id,'caller_state'=>'approved','approved'=>1,'caller_login'=>$row->caller_login,
            'caller_password_hash'=>$row->caller_password_hash,'updated_at'=>$row->updated_at,
        ]);
        if ($saved === false || (!$saved && (!($fresh = CM_FIDO_BPQ_Import::identity_by_id($id)) || self::editorNonce($row) !== self::editorNonce($fresh)))) {
            wp_die('Could not save this caller. Reload the directory and check for changes.', '', ['response'=>400,'back_link'=>true]);
        }
        self::returnToCard($id);
    }

    public static function renderAdmin(int $selected=0): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        global $wpdb;
        $action = admin_url('admin-post.php');
        echo '<h2>Terminal callers and web SYSOP mail</h2>';
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=' . CM_FIDO_Packet_Mail_Settings::TERMINAL_PAGE_SLUG))
            . '">' . esc_html__('Configure terminal applications in Terminal Settings', 'anything-goes-bbs') . '</a></p>';
        $users = CM_FIDO_BPQ_Import::users_table();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The query parameter only selects a read-only view.
        $page = max(1, absint($_GET['caller_page'] ?? 1));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT *
             FROM %i WHERE caller_state<>'' ORDER BY (caller_state='pending') DESC,id DESC LIMIT 26 OFFSET %d",
            $users, min($page - 1, 1000000) * 25));
        if ($selected) $rows=array_filter([CM_FIDO_BPQ_Import::identity_by_id($selected)]);
        foreach (array_slice((array) $rows, 0, 25) as $row) {
            $id = (int) $row->id;
            $account = $row->caller_login ?: (get_userdata((int) $row->wordpress_user_id)->user_login ?? 'WordPress #' . $row->wordpress_user_id);
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display selection. No settings are saved.
            $saved = absint($_GET['saved_caller'] ?? 0) === $id;
            echo '<details id="caller-' . esc_attr((string)$id) . '"' . ($selected || $saved ? ' open' : '') . '><summary>' . esc_html("$account — $row->caller_state") . '</summary>';
            if ($row->caller_login && $row->caller_state === 'approved' && $row->approved) {
                if ($saved) echo '<p role="status">Terminal caller saved.</p>';
                self::identityCard($row);
            }
            echo '<p>' . esc_html(implode(' · ', [$row->full_name, $row->caller_email, $row->caller_qth,
                $row->postal_code, $row->caller_requested_call, $row->home_bbs])) . '</p>';
            $table = self::mailTable();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Use the prepared plugin query against current database state.
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                "SELECT from_sysop,subject,body,created_at FROM %i WHERE caller_id=%d ORDER BY id DESC LIMIT 30", $table, $id)) as $message) {
                echo '<p><strong>' . esc_html(($message->from_sysop ? 'SYSOP' : $account) . ': ' . $message->subject)
                    . '</strong> · ' . esc_html($message->created_at) . ' UTC</p><p>' . nl2br(esc_html($message->body)) . '</p>';
            }
            echo '<form method="post" action="' . esc_url($action) . '">';
            wp_nonce_field('cm_fido_terminal_review');
            echo '<input type="hidden" name="action" value="cm_fido_terminal_review">';
            echo '<input type="hidden" name="caller" value="' . esc_attr((string) $id) . '">';
            if ($row->caller_state === 'pending') {
                submit_button('Approve', 'secondary', 'operation_approve', false);
                submit_button('Reject', 'secondary', 'operation_reject', false);
            } elseif ($row->caller_state === 'approved') {
                submit_button('Revoke access', 'secondary', 'operation_reject', false);
            }
            if ($row->caller_state !== 'rejected') {
                echo '<p><label>Subject <input name="subject" maxlength="255"></label></p>';
                echo '<p><label>Message<br><textarea name="body" maxlength="16000"></textarea></label></p>';
                submit_button('Send private reply', 'secondary', 'operation_reply', false);
                if ($row->caller_login && !$row->wordpress_user_id && (!class_exists(CM_FIDO_Accounts::class) || !CM_FIDO_Accounts::account($id)?->managed)) {
                    echo '<p><label>WordPress username <input name="link_login" autocomplete="off"></label></p>';
                    submit_button('Link WordPress account', 'secondary', 'operation_link', false);
                }
            }
            echo '</form></details>';
        }
        if ($selected) return;
        $pageUrl = admin_url('admin.php?page=cm-fido-packet-users');
        if ($page > 1) {
            echo '<a href="' . esc_url(add_query_arg('caller_page', $page - 1, $pageUrl)) . '">Previous callers</a> ';
        }
        if (count((array) $rows) > 25) {
            echo '<a href="' . esc_url(add_query_arg('caller_page', $page + 1, $pageUrl)) . '">More callers</a>';
        }
    }

    public static function review(): void
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Check the server request method by exact comparison.
        if (!current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Sysop access required.', '', ['response' => 403]);
        }
        check_admin_referer('cm_fido_terminal_review');
        if (isset($_POST['operation_settings'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- posted unslashes scalar fields, and the receiving handler validates their values.
            $minimum = self::parsePasswordMinimum(self::posted($_POST['password_minimum'] ?? null));
            if ($minimum === null) {
                wp_die('Enter a minimum password length from 3 to 72.', '', ['response' => 400, 'back_link' => true]);
            }
            update_option(self::PASSWORD_MIN_OPTION, $minimum, false);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- posted unslashes scalar fields, and the receiving handler validates their values.
            update_option(self::OPTION, self::posted($_POST['enabled'] ?? null) === '1', false);
        } else {
            global $wpdb;
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- posted unslashes scalar fields, and the receiving handler validates their values.
            $id = absint(self::posted($_POST['caller'] ?? null));
            $row = CM_FIDO_BPQ_Import::identity_by_id($id);
            if (!self::active($row)) {
                wp_die('Terminal caller unavailable.', '', ['response' => 404]);
            }
            if (isset($_POST['operation_link'])) {
                $login = isset($_POST['link_login']) && is_string($_POST['link_login']) ? sanitize_text_field(wp_unslash($_POST['link_login'])) : '';
                $user = get_user_by('login', $login);
                if (class_exists(CM_FIDO_Accounts::class) && (CM_FIDO_Accounts::managed($id)
                    || ($user && get_user_meta($user->ID,'_cm_fido_owner',true)))) wp_die('This account is already reserved.');
                if (!$user || !$row->caller_login || $row->wordpress_user_id || self::forWordPress((int) $user->ID)
                    || $wpdb->update(CM_FIDO_BPQ_Import::users_table(), ['wordpress_user_id' => (int) $user->ID], // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update live plugin table state shared by web and long-running workers.
                        ['id' => $id, 'wordpress_user_id' => null, 'caller_state' => $row->caller_state]) !== 1) {
                    wp_die('Choose a WordPress user without an existing BBS identity.', '', ['response' => 409, 'back_link' => true]);
                }
                CM_FIDO_EchoMail::adopt_packet_reader($id, (int) $user->ID);
                CM_FIDO_Packet_Bulletins::adopt_packet_reader($id, (int) $user->ID);
            } elseif (isset($_POST['operation_reply'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- posted unslashes scalar fields, and the receiving handler validates their values.
                $result = self::submitMail($id, self::posted($_POST['subject'] ?? null), self::posted($_POST['body'] ?? null), get_current_user_id());
                if ($result !== 'Local personal mail saved.') {
                    wp_die(esc_html($result), '', ['back_link' => true]);
                }
            } else {
                $approve = isset($_POST['operation_approve']) && $row->caller_state === 'pending';
                if (!$approve && !isset($_POST['operation_reject'])) {
                    wp_die('Choose an approval action.', '', ['response' => 400]);
                }
                $call = $approve ? (string) $row->caller_requested_call : '';
                if ($approve && !self::availableCall($call, $id)) {
                    wp_die('The requested callsign is already claimed. Review the conflicting account before approval.', '', ['response' => 409, 'back_link' => true]);
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write the plugin record directly through wpdb so other processes see the change.
                $result = $wpdb->update(CM_FIDO_BPQ_Import::users_table(), [
                    'caller_state' => $approve ? 'approved' : 'rejected', 'approved' => (int) $approve,
                    'callsign' => $call, 'callsign_key' => $call ?: ($row->caller_login ? self::callerKey($row->caller_login) : 'WEB:' . $row->wordpress_user_id),
                    'caller_reviewed_by' => get_current_user_id(), 'updated_at' => current_time('mysql', true),
                ], ['id' => $id, 'caller_state' => $row->caller_state]);
                if ($result !== 1) {
                    wp_die('Application status could not be updated. Reload the account list.', '', ['response' => 409]);
                }
                if ($approve) {
                    if (class_exists(CM_FIDO_Accounts::class)) CM_FIDO_Accounts::approved($id);
                    CM_FIDO_EchoMail::adopt_packet_reader($id, (int) $row->wordpress_user_id);
                    if ($row->caller_login) self::returnToCard($id);
                }
            }
        }
        $page = isset($_POST['operation_settings']) ? CM_FIDO_Packet_Mail_Settings::TERMINAL_PAGE_SLUG : 'cm-fido-packet-users';
        wp_safe_redirect(admin_url('admin.php?page=' . $page));
        exit;
    }
}
