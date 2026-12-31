<?php
defined('ABSPATH') || exit;

/** Explicit, isolated network exchange queues; nothing here enters RF or the caller file catalog. */
final class CM_FIDO_QWKNet_Exchange
{
    private const LIMIT = 4194304;

    private static function key(string $peer): string { return 'cm_fido_qwknet_exchange_' . strtolower($peer); }

    public static function state(string $peer): array
    {
        $value = get_option(self::key($peer), []);
        return is_array($value) ? $value + ['in' => [], 'out' => []] : ['in' => [], 'out' => []];
    }

    private static function save(string $peer, array $state): void
    {
        if (count($state['in']) + count($state['out']) > 512 || strlen(serialize($state)) > 12 * self::LIMIT) {
            throw new RuntimeException('QWKnet exchange storage limit reached. Review and remove received items.');
        }
        if (!update_option(self::key($peer), $state, false) && self::state($peer) !== $state) {
            throw new RuntimeException('Could not persist QWKnet exchange state.');
        }
    }

    /** The caller holds the peer's database advisory lock. */
    public static function queue(string $peer, array $item): void
    {
        $state = self::state($peer);
        $id = bin2hex(random_bytes(16));
        $item['id'] = $id;
        $state['out'][$id] = $item;
        self::save($peer, $state);
    }

    /** Hub transit uses an explicit peer-to-peer allowlist and a stable queue ID. */
    public static function relay_mail(string $target, string $source, array $message, string $recipient, string $local): void
    {
        $id = hash('sha256', 'relay:' . $source . ':' . $message['msgid'] . ':' . $recipient);
        if (self::removed($target, $id)) { return; }
        $state = self::state($target);
        $state['out'][$id] ??= ['type' => 'relay', 'sender' => $message['sender'], 'recipient' => $recipient,
            'subject' => $message['subject'], 'body' => $message['body'], 'msgid' => $message['msgid'],
            'date' => gmdate('Y-m-d H:i:s'), 'via' => $local . '/' . $source .
                ($message['via'] !== '' ? '/' . $message['via'] : ''), 'source' => $source];
        self::save($target, $state);
    }

    public static function relay_vote(string $target, string $source, string $local, int $conference, array $message): void
    {
        $id = hash('sha256', 'relay-vote:' . $source . ':' . $message['msgid'] . ':' . $conference);
        if (self::removed($target, $id)) { return; }
        $state = self::state($target);
        $event = $message['vote'];
        $event['fields']['conference'] = (string) $conference;
        $event['fields']['sendernetaddr'] = $local . '/' . $source . ($message['via'] !== '' ? '/' . $message['via'] : '');
        $state['out'][$id] ??= ['type' => 'vote', 'conference' => $conference, 'event' => $event, 'relay_source' => $source];
        self::save($target, $state);
    }

    private static function user_map(array $config): array
    {
        return is_array($config['private_users'] ?? null) ? $config['private_users'] : [];
    }

    public static function recipient(array $config, string $name): int|string
    {
        foreach (self::user_map($config) as $alias => $user) {
            if (is_string($alias) && strcasecmp($alias, $name) === 0 && is_string($user)
                && preg_match('/^packet:([1-9][0-9]*)$/D', $user, $match)) {
                $caller = CM_FIDO_QWK_State::caller(0,(int)$match[1]);
                if ($caller && !$caller['user_id'] && $caller['verified'] && $caller['key'] === $user) return $user;
            }
            if (is_string($alias) && strcasecmp($alias, $name) === 0 && is_int($user) && $user > 0) {
                $caller = CM_FIDO_QWK_State::caller($user);
                if ($caller && $caller['user_id'] === $user && $caller['verified']) { return $user; }
            }
        }
        return 0;
    }

    public static function alias(array $config, int|string $user): string
    {
        foreach (self::user_map($config) as $alias => $id) {
            if ($id === $user && is_string($alias) && preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,24}$/D', $alias)
                && self::recipient($config, $alias) === $user) { return $alias; }
        }
        return '';
    }

    public static function file_name(string $name): bool
    {
        return CM_FIDO_Files::valid_filename($name)
            && !preg_match('/(?:\\.MSG|\\.NDX|\\.DAT|\\.QWK|\\.REP)$/iD', $name)
            && !in_array(strtoupper($name), ['DOOR.ID', 'HELLO', 'GOODBYE', 'BBSNEWS', 'HEADERS.DAT', 'VOTING.DAT', 'CONTROL.DAT', 'MESSAGES.DAT', 'NEWFILES.DAT'], true);
    }

    /** Validate all non-message members and return only explicitly authorized payload files. */
    public static function files(string $archive, array $config, string $messageName): array
    {
        $files = [];
        foreach (CM_FIDO_QWK_Codec::network_members($archive) as $name => $data) {
            if ($name === $messageName || in_array($name, ['HEADERS.DAT','VOTING.DAT','CONTROL.DAT','DOOR.ID','NEWFILES.DAT','HELLO','GOODBYE','BBSNEWS','PERSONAL.NDX'], true)
                || preg_match('/^\d+\.NDX$/D', $name)) { continue; }
            if (empty($config['exchange_files']) || !self::file_name($name)) { throw new RuntimeException('Unapproved QWKnet file member.'); }
            $files[$name] = $data;
        }
        return $files;
    }

    private static function removed(string $peer, string $id): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the durable exchange result before retrying the operation.
        return $wpdb->get_var($wpdb->prepare('SELECT result FROM %i WHERE caller_key=%s AND fingerprint=%s',
            $wpdb->prefix . 'cm_fido_qwk_receipts', 'qnetx:' . $peer, $id)) === 'posted';
    }

    /** Store isolated inbound records idempotently before packet acknowledgment. */
    public static function receive(string $peer, array $config, array $messages, array $files): void
    {
        $state = self::state($peer);
        foreach ($messages as $message) {
            if (!empty($message['private'])) {
                $name = $message['recipient'];
                if (!empty($message['recipient_net']) && strcasecmp($message['recipient_net'], $config['node']) !== 0) {
                    throw new RuntimeException('Private federation mail is not addressed to this BBS.');
                }
                if (strcasecmp($name, 'NETMAIL') === 0) {
                    $parts = explode("\n", $message['body'], 2);
                    if (count($parts) !== 2 || !preg_match('/^(.+)@([A-Z0-9]{1,8})$/iD', $parts[0], $m)
                        || strcasecmp($m[2], $config['node']) !== 0) { throw new RuntimeException('Unmapped private federation recipient.'); }
                    $name = $m[1]; $message['body'] = $parts[1];
                }
                if (preg_match('/^(.+)@([A-Z0-9]{1,8})$/iD', $name, $m)) {
                    if (strcasecmp($m[2], $config['node']) !== 0) { throw new RuntimeException('Private mail is not addressed to this BBS.'); }
                    $name = $m[1];
                }
                $owner = self::recipient($config, $name);
                if (!$owner) { throw new RuntimeException('Unmapped private federation recipient.'); }
                $id = hash('sha256', 'mail:' . $message['msgid']);
                $item = ['type' => 'mail', 'owner' => $owner, 'sender' => $message['sender'], 'recipient' => $name,
                    'subject' => $message['subject'], 'body' => $message['body'], 'date'=>gmdate('Y-m-d H:i:s'), 'msgid' => $message['msgid']];
            } elseif (isset($message['vote'])) {
                if (empty($config['exchange_votes']) || !isset($config['areas'][$message['conference']])) {
                    throw new RuntimeException('Voting conference is not permitted.');
                }
                $id = hash('sha256', 'vote:' . $message['conference'] . ':' . $message['msgid']);
                $item = ['type' => 'vote', 'conference' => $message['conference'], 'event' => $message['vote']];
            } else { continue; }
            if (!self::removed($peer, $id)) { $state['in'][$id] ??= $item; }
        }
        foreach ($files as $name => $data) {
            $id = hash('sha256', 'file:' . $name . ':' . hash('sha256', $data));
            if (!self::removed($peer, $id)) { $state['in'][$id] ??= ['type' => 'file', 'name' => $name, 'data' => base64_encode($data)]; }
        }
        self::save($peer, $state);
    }

    /** Append only complete queue entries, retaining an exact manifest until peer acceptance. */
    public static function append(string $peer, array $config, string &$data, string &$headers, string &$voting, array &$files, bool $rep): array
    {
        $ids = [];
        $state = self::state($peer);
        foreach ($state['out'] as $id => $item) {
            $record = $header = $vote = ''; $file = null;
            if (in_array($item['type'], ['mail', 'relay'], true)) {
                if (($item['type'] === 'mail' && self::alias($config, $item['owner']) !== $item['sender']) || ($item['type'] === 'relay' && empty($config['accept_private_relay']))) { throw new RuntimeException('Queued private sender is no longer authorized.'); }
                $row = (object) ['private' => true, 'sender' => $item['sender'], 'recipient' => $item['recipient'],
                    'subject' => $item['subject'], 'body' => $item['body'], 'posted_at' => $item['date'], 'via' => $item['via'] ?? ''];
                if ($rep && str_contains($row->recipient, '@') && strlen($row->recipient) > 25 && empty($config['utf8'])) {
                    $row->body = $row->recipient . "\n" . $row->body; $row->recipient = 'NETMAIL';
                }
                $encoded = CM_FIDO_QWK_Codec::network_record(0, $row, $item['msgid'], strlen($data), !empty($config['utf8']), $rep);
                $record = $encoded['record']; $header = $encoded['headers'];
            } elseif ($item['type'] === 'file' && !empty($config['exchange_files'])) {
                $name = strtoupper($item['name']);
                if (isset($files[$name]) || !self::file_name($name)) { break; }
                $file = base64_decode($item['data'], true);
                if ($file === false) { throw new RuntimeException('Invalid retained network file.'); }
            } elseif ($item['type'] === 'vote' && !empty($config['exchange_votes']) && isset($config['areas'][$item['conference']])) {
                $encoded = CM_FIDO_QWK_Codec::voting_record($item['conference'], $item['event'], strlen($data), $rep);
                $record = $encoded['record']; $vote = $encoded['voting'];
            } else { throw new RuntimeException('Queued network item no longer permitted.'); }
            if (strlen($data . $record . $headers . $header . $voting . $vote) + array_sum(array_map('strlen', $files))
                + strlen($file ?? '') > 3 * 1048576) { break; }
            $data .= $record; $headers .= $header; $voting .= $vote;
            if ($file !== null) { $files[$name] = $file; }
            $ids[] = $id;
            if (count($ids) >= 240) { break; }
        }
        return $ids;
    }

    public static function acknowledge(string $peer, array $ids): void
    {
        if (!$ids) { return; }
        $state = self::state($peer);
        foreach ($ids as $id) {
            if ((($state['out'][$id]['type'] ?? '') === 'relay' || isset($state['out'][$id]['relay_source'])) && !self::removed($peer, $id)) {
                $claim = CM_FIDO_QWK_State::claim_reply('qnetx:' . $peer, $id);
                if ($claim !== 'posted' && !($claim === 'claimed' && CM_FIDO_QWK_State::finish_reply('qnetx:' . $peer, $id, 'posted'))) {
                    throw new RuntimeException('Could not persist private relay receipt.');
                }
            }
            if (($state['out'][$id]['type'] ?? '') === 'mail') {
                // Bound history separately so a full mailbox never prevents a peer acknowledgment.
                $history = 'cm_fido_qnet_sent_'.strtolower($peer).'_'.$state['out'][$id]['owner'];
                $sent = (array)get_option($history,[]);
                $sent[$id] = $state['out'][$id];
                update_option($history,array_slice($sent,-100,null,true),false);
            }
            unset($state['out'][$id]);
        }
        self::save($peer, $state);
    }

    public static function remove(string $peer, string $id, int $user, bool $admin): void
    {
        $state = self::state($peer);
        $item = $state['in'][$id] ?? null;
        if (!$item || ($item['type'] === 'mail' ? $item['owner'] !== $user : !$admin)) { throw new RuntimeException('Item unavailable.'); }
        // Retain a small receipt to suppress reappearance on repeat transfers.
        $claim = CM_FIDO_QWK_State::claim_reply('qnetx:' . $peer, $id);
        if ($claim !== 'posted' && !($claim === 'claimed' && CM_FIDO_QWK_State::finish_reply('qnetx:' . $peer, $id, 'posted'))) {
            throw new RuntimeException('Could not persist received item removal receipt.');
        }
        unset($state['in'][$id]);
        self::save($peer, $state);
    }
}
