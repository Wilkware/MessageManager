<?php

/**
 * MessageList.php
 *
 * Data logic of the Message Manager (pure functions, no kernel calls).
 *
 * @package       traits
 * @author        Heiko Wilknitz <heiko@wilkware.de>
 * @copyright     2026 Heiko Wilknitz
 * @link          https://wilkware.de
 * @license       https://creativecommons.org/licenses/by-nc-sa/4.0/ CC BY-NC-SA 4.0
 */

declare(strict_types=1);

/** @symcon-namespace */

namespace Wilkware\MessageManager;

/**
 * Data logic of the message list.
 *
 * All functions work on the message array (number => message) and get the current time as parameter,
 * so they can be tested without a kernel. Reading and writing the attributes is the job of the module.
 */
final class MessageList
{
    /** Message types => [legacy number, rank] (rank 1 = most important) */
    public const TYPES = [
        'error' => [1, 1],
        'warn'  => [2, 2],
        'event' => [4, 3],
        'task'  => [3, 4],
        'info'  => [0, 5],
    ];

    /** Types which can be snoozed */
    public const SNOOZE_TYPES = ['task', 'warn'];  // default, the module makes it configurable

    /** Snooze: in x minutes */
    public const SNOOZE_MINUTES = 0;
    /** Snooze: today at */
    public const SNOOZE_TODAY = 1;
    /** Snooze: tomorrow at */
    public const SNOOZE_TOMORROW = 2;
    /** Snooze: weekday at (10 = Sunday ... 16 = Saturday, like date('w')) */
    public const SNOOZE_WEEKDAY = 10;

    /** Default icon */
    public const DEFAULT_IMAGE = 'message';

    /** Icon names of the former Symcon icon set used by callers => Font Awesome name */
    public const LEGACY_ICONS = [
        'Alert'       => 'bell-on',
        'Battery'     => 'car-battery',
        'Calendar'    => 'calendar-day',
        'Car'         => 'car-side',
        'Database'    => 'database',
        'Download'    => 'download',
        'Gauge'       => 'gauge',
        'Gear'        => 'wrench-simple',
        'IPS'         => 'house',
        'Mail'        => 'envelope',
        'Motion'      => 'person-running',
        'Shower'      => 'shower',
        'Ventilation' => 'fan',
        'WindSpeed'   => 'windsock',
        'Window-0'    => 'window-frame-open',
        'Window-100'  => 'window-frame',
    ];

    /** Maximum number of snooze times */
    public const MAX_SNOOZE_TIMES = 5;

    /** Maximum length of a snooze caption */
    public const MAX_SNOOZE_CAPTION = 16;

    /** Longest interval of the cleanup timer in seconds */
    public const MAX_INTERVAL = 86400;

    /** Allowed fields of the options */
    private const OPTION_FIELDS = ['key', 'expires', 'removable', 'image', 'open', 'push', 'source', 'count', 'notification'];

    /** Content of the bridge script which replaces the former script ({VERSION}, {INSTANCE} are filled in) */
    private const BRIDGE = <<<'BRIDGE'
        <?php

        declare(strict_types=1);

        ################################################################################
        # Message bridge
        # Version:  {VERSION}
        #
        # WWXMM-BRIDGE: forwards the calls of the former message script to the module
        # Message Manager. Scripts and modules call this script exactly as before
        # (IPS_RunScriptWaitEx), the message numbers continue.
        # Created by the Message Manager ("Take over the former script").
        ################################################################################

        $mmID = {INSTANCE}; // ID of the Message Manager instance

        if (($_IPS['SENDER'] ?? '') === 'Execute') {
            echo 'Bridge to the Message Manager #' . $mmID;
            return;
        }
        if (($_IPS['SENDER'] ?? '') !== 'RunScript') {
            return;
        }
        if (!IPS_InstanceExists($mmID) || !function_exists('WWXMM_AddMessage')) {
            trigger_error('Message bridge: Message Manager #' . $mmID . ' not available', E_USER_WARNING);
            echo 0;
            return;
        }

        $filter = fn (array $filter): string => (string) json_encode($filter);
        $result = 0;
        switch ($_IPS['action'] ?? '') {
            case 'add':
                $options = array_intersect_key($_IPS, array_flip(['key', 'expires', 'removable', 'image', 'open', 'push', 'source', 'count', 'notification']));
                $result = WWXMM_AddMessage($mmID, (string) ($_IPS['text'] ?? ''), (string) ($_IPS['type'] ?? 'info'), (string) json_encode($options));
                break;
            case 'remove':
                if (isset($_IPS['number'])) {
                    $result = WWXMM_RemoveMessages($mmID, $filter(['number' => (int) $_IPS['number']]));
                } elseif (isset($_IPS['key'])) {
                    $result = WWXMM_RemoveMessages($mmID, $filter(['key' => (string) $_IPS['key']]));
                } elseif (isset($_IPS['type'])) {
                    WWXMM_RemoveMessages($mmID, $filter(['type' => (string) $_IPS['type']]));
                    $result = 1;
                }
                break;
            case 'removeType': // up to script v7
                WWXMM_RemoveMessages($mmID, $filter(['type' => (string) ($_IPS['type'] ?? '')]));
                $result = 1;
                break;
            case 'removeAll': // up to script v7
            case 'clear':
                WWXMM_RemoveMessages($mmID, $filter(['all' => true]));
                $result = 1;
                break;
            case 'count':
                if (isset($_IPS['key'])) {
                    $result = WWXMM_CountMessages($mmID, $filter(['key' => (string) $_IPS['key']]));
                } elseif (isset($_IPS['type'])) {
                    $result = WWXMM_CountMessages($mmID, $filter(['type' => (string) $_IPS['type']]));
                } else {
                    $result = WWXMM_CountMessages($mmID, '');
                }
                break;
            case 'status':
                $names = [0 => 'info', 1 => 'error', 2 => 'warn', 3 => 'task', 4 => 'event'];
                $status = @IPS_GetObjectIDByIdent('Status', $mmID);
                $result = ($status !== false) ? ($names[GetValueInteger($status)] ?? 'none') : 'none';
                break;
            case 'render':
                $result = 1;
                break;
        }
        echo $result;

        BRIDGE;

    /**
     * Converts a type name or legacy number (0-4) to the type name.
     *
     * @param mixed $type Type name (case insensitive) or number
     *
     * @return string|null Type name, null if unknown
     */
    public static function NormalizeType(mixed $type): ?string
    {
        if (is_string($type) && isset(self::TYPES[strtolower(trim($type))])) {
            return strtolower(trim($type));
        }
        if (is_int($type) || (is_string($type) && preg_match('/^\d+$/', trim($type)))) {
            foreach (self::TYPES as $name => [$number]) {
                if ($number === (int) $type) {
                    return $name;
                }
            }
        }
        return null;
    }

    /**
     * Returns the legacy number of a type (0-4).
     *
     * @param string $type Type name
     *
     * @return int Number, info (0) if unknown
     */
    public static function TypeNumber(string $type): int
    {
        return self::TYPES[$type][0] ?? 0;
    }

    /**
     * Returns the rank of a type (1 = error ... 5 = info).
     *
     * @param string $type Type name
     *
     * @return int Rank, 6 if unknown
     */
    public static function Rank(string $type): int
    {
        return self::TYPES[$type][1] ?? 6;
    }

    /**
     * Decodes the attribute value of the messages.
     *
     * @param string $json JSON of the attribute
     *
     * @return array<int, array<string, mixed>> Messages (number => message)
     */
    public static function Decode(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $messages = [];
        foreach ($data as $number => $message) {
            if (is_array($message) && ((int) $number > 0)) {
                $messages[(int) $number] = $message;
            }
        }
        ksort($messages);
        return $messages;
    }

    /**
     * Encodes the messages for the attribute (always as JSON object).
     *
     * @param array<int, array<string, mixed>> $messages Messages
     *
     * @return string JSON
     */
    public static function Encode(array $messages): string
    {
        ksort($messages);
        return (string) json_encode((object) $messages);
    }

    /**
     * Parses the options of AddMessage.
     *
     * @param string $json Options as JSON object, empty for defaults
     * @param int    $now  Current time
     *
     * @return array{0: array<string, mixed>|null, 1: string[]} Options with all fields (null if invalid) and list of problems
     */
    public static function ParseOptions(string $json, int $now): array
    {
        $options = ['key' => '', 'expires' => 0, 'removable' => false, 'image' => self::DEFAULT_IMAGE, 'open' => 0, 'push' => false, 'source' => 0, 'count' => false, 'notification' => 0];
        $errors = [];
        if (trim($json) === '') {
            return [$options, $errors];
        }
        $data = json_decode($json, true);
        if (!is_array($data) || (($data !== []) && array_is_list($data))) {
            return [null, ['Invalid options: ' . $json]];
        }
        foreach ($data as $field => $value) {
            if (!in_array($field, self::OPTION_FIELDS, true)) {
                $errors[] = 'Unknown option: ' . $field;
                continue;
            }
            switch ($field) {
                case 'key':
                case 'image':
                    if (is_string($value) || is_int($value)) {
                        $options[$field] = trim((string) $value);
                    }
                    break;
                case 'expires':
                case 'open':
                case 'source':
                case 'notification':
                    if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
                        $options[$field] = (int) $value;
                    }
                    break;
                default:
                    $options[$field] = self::ToBool($value);
                    break;
            }
        }
        if ($options['image'] === '') {
            $options['image'] = self::DEFAULT_IMAGE;
        }
        if ($options['expires'] <= $now) {
            $options['expires'] = 0;
        }
        if ($options['open'] < 0) {
            $options['open'] = 0;
        }
        if ($options['source'] < 0) {
            $options['source'] = 0;
        }
        if ($options['key'] === '') {
            $options['count'] = false;
        }
        return [$options, $errors];
    }

    /**
     * Adds a message or updates the message with the same key.
     *
     * @param array<int, array<string, mixed>> $messages    Messages
     * @param int                              $lastNumber  Last assigned number (never reset)
     * @param string                           $text        Message text (not empty)
     * @param string                           $type        Type name
     * @param array<string, mixed>             $options     Options from ParseOptions
     * @param int                              $now         Current time
     * @param int                              $maxMessages Maximum number of messages (0 = unlimited)
     *
     * @return array{messages: array<int, array<string, mixed>>, lastNumber: int, number: int, isNew: bool, push: bool, dropped: int[]}
     */
    public static function Add(array $messages, int $lastNumber, string $text, string $type, array $options, int $now, int $maxMessages): array
    {
        $number = ($options['key'] !== '') ? self::FindKey($messages, (string) $options['key']) : 0;
        $isNew = ($number === 0);
        $old = $isNew ? [] : $messages[$number];
        if ($isNew) {
            $number = ++$lastNumber;
        }
        $repeat = !$isNew && ($options['count'] === true);
        $snooze = $isNew ? 0 : (int) ($old['snooze'] ?? 0);
        if ($type === 'error') {
            $snooze = 0;
        }
        // Notification the caller has sent itself (an update without one keeps the known one)
        $notification = max(0, (int) ($options['notification'] ?? 0));
        $messages[$number] = [
            'timestamp'    => $now,
            'text'         => $text,
            'type'         => $type,
            'expires'      => (int) $options['expires'],
            'removable'    => (bool) $options['removable'],
            'image'        => (string) $options['image'],
            'open'         => (int) $options['open'],
            'key'          => (string) $options['key'],
            'source'       => (int) $options['source'],
            'count'        => $repeat ? ((int) ($old['count'] ?? 1)) + 1 : 1,
            'first'        => $repeat ? (int) ($old['first'] ?? $old['timestamp'] ?? $now) : $now,
            'push'         => $isNew ? (bool) $options['push'] : ((bool) ($old['push'] ?? false) || (bool) $options['push']),
            'snooze'       => $snooze,
            'notification' => ($notification > 0) ? $notification : (int) ($old['notification'] ?? 0),
            'visu'         => ($notification > 0) ? (int) ($options['visu'] ?? 0) : (int) ($old['visu'] ?? 0),
        ];
        $dropped = [];
        while (($maxMessages > 0) && (count($messages) > $maxMessages)) {
            $victim = self::LeastImportant($messages);
            unset($messages[$victim]);
            $dropped[] = $victim;
        }
        $added = isset($messages[$number]);
        return [
            'messages'   => $messages,
            'lastNumber' => $lastNumber,
            'number'     => $added ? $number : 0,
            'isNew'      => $isNew,
            'push'       => $added && $isNew && ($options['push'] === true) && ($notification === 0),
            'dropped'    => $dropped,
        ];
    }

    /**
     * Removes expired, too old and orphaned messages and wakes up snoozed messages.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param int                              $now      Current time
     * @param array<string, int>               $maxAge   Maximum age in days per type (0 = never)
     * @param callable|null                    $exists   Check if a source instance still exists (fn(int): bool)
     *
     * @return array{messages: array<int, array<string, mixed>>, removed: int[], woken: int[]}
     */
    public static function Cleanup(array $messages, int $now, array $maxAge, ?callable $exists = null): array
    {
        $removed = [];
        $woken = [];
        foreach ($messages as $number => $message) {
            $expires = (int) ($message['expires'] ?? 0);
            $age = $maxAge[$message['type'] ?? ''] ?? 0;
            $source = (int) ($message['source'] ?? 0);
            if ((($expires > 0) && ($expires <= $now))
                || (($age > 0) && ((int) ($message['timestamp'] ?? 0) <= $now - $age * 86400))
                || (($source > 0) && ($exists !== null) && !$exists($source))) {
                unset($messages[$number]);
                $removed[] = $number;
                continue;
            }
            $snooze = (int) ($message['snooze'] ?? 0);
            if (($snooze > 0) && ($snooze <= $now)) {
                $messages[$number]['snooze'] = 0;
                $woken[] = $number;
            }
        }
        return ['messages' => $messages, 'removed' => $removed, 'woken' => $woken];
    }

    /**
     * Seconds until the next message is due (expiry, maximum age or end of snooze).
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param int                              $now      Current time
     * @param array<string, int>               $maxAge   Maximum age in days per type (0 = never)
     *
     * @return int Seconds (1 ... MAX_INTERVAL)
     */
    public static function NextDue(array $messages, int $now, array $maxAge): int
    {
        $due = $now + self::MAX_INTERVAL;
        foreach ($messages as $message) {
            $candidates = [(int) ($message['expires'] ?? 0), (int) ($message['snooze'] ?? 0)];
            $age = $maxAge[$message['type'] ?? ''] ?? 0;
            if ($age > 0) {
                $candidates[] = (int) ($message['timestamp'] ?? 0) + $age * 86400;
            }
            foreach ($candidates as $time) {
                if ($time > 0) {
                    $due = min($due, $time);
                }
            }
        }
        return max(1, min(self::MAX_INTERVAL, $due - $now));
    }

    /**
     * Parses a filter for RemoveMessages, CountMessages and ListMessages.
     *
     * @param string $json Filter as JSON object, empty = no filter
     *
     * @return array{0: array<string, mixed>|null, 1: string} Filter (null if invalid) and problem
     */
    public static function ParseFilter(string $json): array
    {
        if (trim($json) === '') {
            return [[], ''];
        }
        $data = json_decode($json, true);
        if (!is_array($data) || (($data !== []) && array_is_list($data))) {
            return [null, 'Invalid filter: ' . $json];
        }
        $filter = [];
        foreach ($data as $field => $value) {
            switch ($field) {
                case 'number':
                    $list = self::ToIntList($value);
                    if ($list === null) {
                        return [null, 'Invalid filter value for number'];
                    }
                    $filter['number'] = $list;
                    break;
                case 'key':
                    // Same as the option key: text or integer, stored as trimmed text
                    $list = is_array($value) ? $value : [$value];
                    if (($list === []) || (count(array_filter($list, fn ($item): bool => is_string($item) || is_int($item))) !== count($list))) {
                        return [null, 'Invalid filter value for key'];
                    }
                    $filter['key'] = array_map(fn ($item): string => trim((string) $item), array_values($list));
                    break;
                case 'type':
                    $types = [];
                    foreach ((is_array($value) ? $value : [$value]) as $item) {
                        $type = self::NormalizeType($item);
                        if ($type === null) {
                            return [null, 'Invalid filter value for type'];
                        }
                        $types[] = $type;
                    }
                    if ($types === []) {
                        return [null, 'Invalid filter value for type'];
                    }
                    $filter['type'] = $types;
                    break;
                case 'source':
                case 'before':
                    if (!is_int($value)) {
                        return [null, 'Invalid filter value for ' . $field];
                    }
                    $filter[$field] = $value;
                    break;
                case 'all':
                    if ($value !== true) {
                        return [null, 'Invalid filter value for all'];
                    }
                    $filter['all'] = true;
                    break;
                default:
                    return [null, 'Unknown filter field: ' . $field];
            }
        }
        if (isset($filter['all']) && (count($filter) > 1)) {
            return [null, 'Filter field all must be used alone'];
        }
        return [$filter, ''];
    }

    /**
     * Returns the numbers of all messages matching the filter (all fields must match).
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param array<string, mixed>             $filter   Filter from ParseFilter
     * @param bool                             $remove   Empty filter matches nothing (remove) or everything (count, get)
     *
     * @return int[] Numbers
     */
    public static function Match(array $messages, array $filter, bool $remove): array
    {
        if ($filter === []) {
            return $remove ? [] : array_keys($messages);
        }
        if (isset($filter['all'])) {
            return array_keys($messages);
        }
        $result = [];
        foreach ($messages as $number => $message) {
            if ((isset($filter['number']) && !in_array($number, $filter['number'], true))
                || (isset($filter['key']) && !in_array((string) ($message['key'] ?? ''), $filter['key'], true))
                || (isset($filter['type']) && !in_array($message['type'] ?? '', $filter['type'], true))
                || (isset($filter['source']) && ((int) ($message['source'] ?? 0) !== $filter['source']))
                || (isset($filter['before']) && ((int) ($message['timestamp'] ?? 0) >= $filter['before']))) {
                continue;
            }
            $result[] = $number;
        }
        return $result;
    }

    /**
     * Number of the message with the given key.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param string                           $key      Key
     *
     * @return int Number, 0 if not found
     */
    public static function FindKey(array $messages, string $key): int
    {
        foreach ($messages as $number => $message) {
            if (($message['key'] ?? '') === $key) {
                return $number;
            }
        }
        return 0;
    }

    /**
     * Counts the visible (not snoozed) messages per type.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     *
     * @return array<string, int> Type => count (all types, in rank order)
     */
    public static function Counts(array $messages): array
    {
        $counts = array_fill_keys(array_keys(self::TYPES), 0);
        foreach ($messages as $message) {
            if (((int) ($message['snooze'] ?? 0) === 0) && isset($counts[$message['type'] ?? ''])) {
                $counts[$message['type']]++;
            }
        }
        return $counts;
    }

    /**
     * Most important type of the visible (not snoozed) messages.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     *
     * @return int Legacy number of the type, -1 if there is none
     */
    public static function Status(array $messages): int
    {
        foreach (self::Counts($messages) as $type => $count) {
            if ($count > 0) {
                return self::TypeNumber($type);
            }
        }
        return -1;
    }

    /**
     * Sorts the messages for the display.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param bool                             $priority Sort by type rank first
     * @param bool                             $newest   Newest first, otherwise oldest first
     *
     * @return int[] Numbers in display order
     */
    public static function Sort(array $messages, bool $priority, bool $newest): array
    {
        $numbers = array_keys($messages);
        usort($numbers, function (int $a, int $b) use ($messages, $priority, $newest): int
        {
            $rank = $priority ? self::Rank((string) $messages[$a]['type']) <=> self::Rank((string) $messages[$b]['type']) : 0;
            $time = ((int) $messages[$a]['timestamp'] <=> (int) $messages[$b]['timestamp']) ?: ($a <=> $b);
            return $rank ?: ($newest ? -$time : $time);
        });
        return $numbers;
    }

    /**
     * Calculates the time a snoozed message comes back.
     *
     * @param int $when    SNOOZE_MINUTES, SNOOZE_TODAY, SNOOZE_TOMORROW or SNOOZE_WEEKDAY + weekday (0 = Sunday)
     * @param int $minutes Minutes (only SNOOZE_MINUTES)
     * @param int $hour    Hour (not SNOOZE_MINUTES)
     * @param int $minute  Minute (not SNOOZE_MINUTES)
     * @param int $now     Current time
     *
     * @return int|null Time, null if not possible (e.g. today at a time already passed)
     */
    public static function SnoozeTime(int $when, int $minutes, int $hour, int $minute, int $now): ?int
    {
        if ($when === self::SNOOZE_MINUTES) {
            return $now + max(1, $minutes) * 60;
        }
        if (($hour < 0) || ($hour > 23) || ($minute < 0) || ($minute > 59)) {
            return null;
        }
        $day = (int) date('j', $now);
        $month = (int) date('n', $now);
        $year = (int) date('Y', $now);
        if ($when === self::SNOOZE_TODAY) {
            $time = mktime($hour, $minute, 0, $month, $day, $year);
            return ($time > $now) ? $time : null;
        }
        if ($when === self::SNOOZE_TOMORROW) {
            return mktime($hour, $minute, 0, $month, $day + 1, $year);
        }
        $weekday = $when - self::SNOOZE_WEEKDAY;
        if (($weekday < 0) || ($weekday > 6)) {
            return null;
        }
        $ahead = ($weekday - (int) date('w', $now) + 7) % 7;
        $time = mktime($hour, $minute, 0, $month, $day + $ahead, $year);
        if ($time <= $now) {
            $time = mktime($hour, $minute, 0, $month, $day + $ahead + 7, $year);
        }
        return $time;
    }

    /**
     * Snoozes a message (only the allowed types).
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param int                              $number   Message number
     * @param int                              $until    Time the message comes back
     * @param int                              $now      Current time
     * @param string[]                         $types    Types that can be snoozed
     *
     * @return array<int, array<string, mixed>>|null Messages, null if not allowed
     */
    public static function Snooze(array $messages, int $number, int $until, int $now, array $types = self::SNOOZE_TYPES): ?array
    {
        if (!isset($messages[$number]) || !in_array($messages[$number]['type'] ?? '', $types, true) || ($until <= $now)) {
            return null;
        }
        $messages[$number]['snooze'] = $until;
        return $messages;
    }

    /**
     * Brings a snoozed message back.
     *
     * @param array<int, array<string, mixed>> $messages Messages
     * @param int                              $number   Message number
     *
     * @return array<int, array<string, mixed>>|null Messages, null if not snoozed
     */
    public static function Wake(array $messages, int $number): ?array
    {
        if (((int) ($messages[$number]['snooze'] ?? 0)) === 0) {
            return null;
        }
        $messages[$number]['snooze'] = 0;
        return $messages;
    }

    /**
     * Finds the notifications which are done after a change: message removed or just snoozed, notification replaced.
     *
     * @param array<int, array<string, mixed>> $before Messages before the change
     * @param array<int, array<string, mixed>> $after  Messages after the change
     *
     * @return array{messages: array<int, array<string, mixed>>, notifications: array<int, int>} Messages after the change and notification ID => visualization ID
     */
    public static function DetachNotifications(array $before, array $after): array
    {
        $notifications = [];
        foreach ($before as $number => $message) {
            $notification = (int) ($message['notification'] ?? 0);
            if ($notification <= 0) {
                continue;
            }
            $same = (int) ($after[$number]['notification'] ?? 0) === $notification;
            $snoozed = ((int) ($message['snooze'] ?? 0) === 0) && ((int) ($after[$number]['snooze'] ?? 0) > 0);
            if ($same && !$snoozed) {
                continue;
            }
            $notifications[$notification] = (int) ($message['visu'] ?? 0);
            if ($same) {
                $after[$number]['notification'] = 0;
            }
        }
        return ['messages' => $after, 'notifications' => $notifications];
    }

    /**
     * Imports the messages of the former script (data variable, all versions).
     *
     * @param array<int, array<string, mixed>> $messages   Own messages
     * @param int                              $lastNumber Own last number
     * @param mixed                            $legacy     Decoded content of the variable "Daten"
     * @param int                              $legacyLast Value of the variable "Meldungsnummer"
     * @param int                              $now        Current time
     *
     * @return array{messages: array<int, array<string, mixed>>, lastNumber: int, imported: int[], skipped: int[]}
     */
    public static function Import(array $messages, int $lastNumber, mixed $legacy, int $legacyLast, int $now): array
    {
        $imported = [];
        $skipped = [];
        $highest = max($lastNumber, $legacyLast);
        foreach (is_array($legacy) ? $legacy : [] as $number => $old) {
            $number = (int) $number;
            if (($number <= 0) || !is_array($old)) {
                continue;
            }
            $highest = max($highest, $number);
            $expires = (int) ($old['expires'] ?? 0);
            $text = trim((string) ($old['text'] ?? ''));
            if (isset($messages[$number]) || ($text === '') || (($expires > 0) && ($expires <= $now))) {
                $skipped[] = $number;
                continue;
            }
            $timestamp = (int) ($old['timestamp'] ?? $now);
            $image = trim((string) ($old['image'] ?? ''));
            $open = (int) ($old['open'] ?? 0);
            $messages[$number] = [
                'timestamp' => $timestamp,
                'text'      => $text,
                'type'      => self::NormalizeType($old['type'] ?? 0) ?? 'info',
                'expires'   => $expires,
                'removable' => ($old['removable'] ?? false) === true,
                'image'     => ($image !== '') ? $image : self::DEFAULT_IMAGE,
                'open'      => max(0, $open),
                'key'       => (string) ($old['key'] ?? ''),
                'source'    => 0,
                'count'     => 1,
                'first'     => $timestamp,
                'push'      => false,
                'snooze'    => 0,
            ];
            $imported[] = $number;
        }
        ksort($messages);
        sort($imported);
        sort($skipped);
        return ['messages' => $messages, 'lastNumber' => $highest, 'imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * Recognizes the former script, a bridge or a foreign script by its content.
     *
     * @param string $content Script content
     *
     * @return array{kind: string, version: string, hooks: string[], instance: int}
     *               kind: 'legacy' (former script or copy), 'bridge' or 'unknown'
     */
    public static function DetectScript(string $content): array
    {
        $version = preg_match('/^#\s*Version:\s*(\d+(?:\.\d+)*)/m', $content, $match) ? $match[1] : '';
        $result = ['kind' => 'unknown', 'version' => $version, 'hooks' => [], 'instance' => 0];
        if (str_contains($content, 'WWXMM-BRIDGE')) {
            $result['kind'] = 'bridge';
            $result['instance'] = preg_match('/^\$mmID\s*=\s*(\d+)\s*;/m', $content, $match) ? (int) $match[1] : 0;
            return $result;
        }
        $functions = 0;
        foreach (['AddMessage', 'RemoveMessage', 'RenderMessages'] as $name) {
            if (preg_match('/^\s*function\s+' . $name . '\s*\(/mi', $content)) {
                $functions++;
            }
        }
        if ($functions === 3) {
            $result['kind'] = 'legacy';
            preg_match_all('#/hook/([A-Za-z0-9_\-]+)#', $content, $matches);
            $result['hooks'] = array_values(array_unique($matches[1]));
        }
        return $result;
    }

    /**
     * Content of the bridge script which replaces the former script.
     *
     * @param int    $instanceID ID of the Message Manager instance
     * @param string $version    Version of the bridge (shown in the script header)
     *
     * @return string Script content
     */
    public static function Bridge(int $instanceID, string $version): string
    {
        return str_replace(['{VERSION}', '{INSTANCE}'], [$version, (string) $instanceID], self::BRIDGE);
    }

    /**
     * Converts a message text to plain text (former scripts allowed HTML markup).
     *
     * @param string $text Message text
     *
     * @return string Text without tags and entities, whitespace collapsed
     */
    public static function PlainText(string $text): string
    {
        $text = preg_replace('/<br\s*\/?>/i', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Converts an icon name to a Font Awesome name (former Symcon names are mapped).
     *
     * @param string $image Icon name
     *
     * @return string Font Awesome name, DEFAULT_IMAGE if unknown
     */
    public static function IconName(string $image): string
    {
        $image = trim($image);
        if (isset(self::LEGACY_ICONS[$image])) {
            return self::LEGACY_ICONS[$image];
        }
        return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $image) ? $image : self::DEFAULT_IMAGE;
    }

    /**
     * Parses the list of snooze times from the configuration (at most MAX_SNOOZE_TIMES rows).
     *
     * @param string $json Value of the list property
     *
     * @return array<int, array{active: bool, caption: string, when: int, minutes: int, hour: int, minute: int}> Row index => snooze time
     */
    public static function ParseSnoozeTimes(string $json): array
    {
        $rows = json_decode($json, true);
        $result = [];
        foreach (is_array($rows) ? array_slice(array_values($rows), 0, self::MAX_SNOOZE_TIMES) : [] as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $time = is_string($row['Time'] ?? null) ? json_decode($row['Time'], true) : null;
            $caption = mb_substr(trim((string) ($row['Caption'] ?? '')), 0, self::MAX_SNOOZE_CAPTION);
            $result[$index] = [
                'active'  => (($row['Active'] ?? false) === true) && ($caption !== ''),
                'caption' => $caption,
                'when'    => (int) ($row['When'] ?? self::SNOOZE_MINUTES),
                'minutes' => max(1, (int) ($row['Minutes'] ?? 60)),
                'hour'    => is_array($time) ? (int) ($time['hour'] ?? 0) : 0,
                'minute'  => is_array($time) ? (int) ($time['minute'] ?? 0) : 0,
            ];
        }
        return $result;
    }

    /**
     * Number of the least important message (lowest rank, then oldest).
     *
     * @param array<int, array<string, mixed>> $messages Messages (not empty)
     *
     * @return int Number
     */
    private static function LeastImportant(array $messages): int
    {
        $victim = 0;
        $best = null;
        foreach ($messages as $number => $message) {
            $score = [-self::Rank((string) $message['type']), (int) $message['timestamp'], $number];
            if (($best === null) || ($score < $best)) {
                $best = $score;
                $victim = $number;
            }
        }
        return $victim;
    }

    /**
     * Converts option values to bool (true, 1, '1', 'true').
     *
     * @param mixed $value Value
     *
     * @return bool Result
     */
    private static function ToBool(mixed $value): bool
    {
        return ($value === true) || ($value === 1) || (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true'], true));
    }

    /**
     * Converts a number or a list of numbers.
     *
     * @param mixed $value Number or list
     *
     * @return int[]|null Numbers, null if invalid
     */
    private static function ToIntList(mixed $value): ?array
    {
        $list = is_array($value) ? $value : [$value];
        if (($list === []) || (count(array_filter($list, 'is_int')) !== count($list))) {
            return null;
        }
        return array_values($list);
    }
}
