<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wilkware\MessageManager\MessageList;

require_once __DIR__ . '/../libs/MessageList.php';

/**
 * Tests the data logic of the Message Manager (MessageList).
 */
class MessageListTest extends TestCase
{
    /** Default maximum age (days) as registered in the module */
    private const MAX_AGE = ['error' => 0, 'warn' => 0, 'event' => 3, 'task' => 0, 'info' => 7];

    /** Current time of the tests: Tuesday, 22.12.2026 10:00 */
    private int $now = 0;

    /**
     * Fixes timezone and time.
     *
     * @return void
     */
    protected function setUp(): void
    {
        date_default_timezone_set('Europe/Berlin');
        $this->now = (int) mktime(10, 0, 0, 12, 22, 2026);
        parent::setUp();
    }

    /**
     * Type names, legacy numbers and unknown types.
     *
     * @return void
     */
    public function testTypes(): void
    {
        $this->assertSame('warn', MessageList::NormalizeType('WARN'));
        $this->assertSame('info', MessageList::NormalizeType(0));
        $this->assertSame('error', MessageList::NormalizeType('1'));
        $this->assertSame('task', MessageList::NormalizeType(3));
        $this->assertSame('event', MessageList::NormalizeType(4));
        $this->assertNull(MessageList::NormalizeType(5));
        $this->assertNull(MessageList::NormalizeType('warning'));
        $this->assertNull(MessageList::NormalizeType(''));
        $this->assertSame(2, MessageList::TypeNumber('warn'));
        $this->assertSame([1, 2, 3, 4, 5], array_map([MessageList::class, 'Rank'], ['error', 'warn', 'event', 'task', 'info']));
    }

    /**
     * Options: defaults, conversions, invalid values.
     *
     * @return void
     */
    public function testOptions(): void
    {
        [$options, $errors] = MessageList::ParseOptions('', $this->now);
        $this->assertSame(['key' => '', 'expires' => 0, 'removable' => false, 'image' => 'message', 'open' => 0, 'push' => false, 'source' => 0, 'count' => false, 'notification' => 0], $options);
        $this->assertSame([], $errors);

        [$options, $errors] = MessageList::ParseOptions((string) json_encode([
            'key' => 'battery', 'expires' => $this->now - 1, 'removable' => true, 'image' => '', 'open' => -1, 'push' => 'true', 'count' => true, 'foo' => 1,
        ]), $this->now);
        $this->assertSame('battery', $options['key']);
        $this->assertSame(0, $options['expires'], 'Expiry in the past means no expiry');
        $this->assertTrue($options['removable']);
        $this->assertSame('message', $options['image']);
        $this->assertSame(0, $options['open']);
        $this->assertTrue($options['push']);
        $this->assertTrue($options['count']);
        $this->assertSame(['Unknown option: foo'], $errors);

        [$options] = MessageList::ParseOptions('{"count":true}', $this->now);
        $this->assertFalse($options['count'], 'Counter only with key');

        $this->assertNull(MessageList::ParseOptions('{broken', $this->now)[0]);
        $this->assertNull(MessageList::ParseOptions('[1,2]', $this->now)[0]);
        $this->assertNotNull(MessageList::ParseOptions('[]', $this->now)[0], 'Empty array from json_encode([])');
    }

    /**
     * New messages get rising numbers, a key updates the existing message without second push.
     *
     * @return void
     */
    public function testAddAndKey(): void
    {
        $first = $this->Add([], 100, 'Battery low', 'warn', ['key' => 'battery', 'push' => true]);
        $this->assertSame(101, $first['number']);
        $this->assertTrue($first['isNew']);
        $this->assertTrue($first['push']);

        $second = $this->Add($first['messages'], $first['lastNumber'], 'Door open', 'info', [], 60);
        $this->assertSame(102, $second['number']);

        $update = $this->Add($second['messages'], $second['lastNumber'], '2 batteries low', 'error', ['key' => 'battery', 'push' => true], 120);
        $this->assertSame(101, $update['number'], 'Number stays');
        $this->assertSame(102, $update['lastNumber'], 'No new number');
        $this->assertFalse($update['isNew']);
        $this->assertFalse($update['push'], 'No second push');
        $this->assertSame('2 batteries low', $update['messages'][101]['text']);
        $this->assertSame('error', $update['messages'][101]['type']);
        $this->assertSame($this->now + 120, $update['messages'][101]['timestamp']);
        $this->assertSame(1, $update['messages'][101]['count'], 'Without count option no counter');
    }

    /**
     * Counter: rises with the key, keeps the first time, starts at 1 again after removal.
     *
     * @return void
     */
    public function testCounter(): void
    {
        $options = ['key' => 'motion', 'count' => true];
        $result = $this->Add([], 0, 'Motion driveway', 'event', $options);
        for ($i = 1; $i <= 4; $i++) {
            $result = $this->Add($result['messages'], $result['lastNumber'], 'Motion driveway', 'event', $options, $i * 60);
        }
        $message = $result['messages'][1];
        $this->assertSame(5, $message['count']);
        $this->assertSame($this->now, $message['first']);
        $this->assertSame($this->now + 240, $message['timestamp']);

        unset($result['messages'][1]);
        $again = $this->Add($result['messages'], $result['lastNumber'], 'Motion driveway', 'event', $options, 300);
        $this->assertSame(2, $again['number']);
        $this->assertSame(1, $again['messages'][2]['count']);
    }

    /**
     * Limit: the oldest message of the lowest rank is dropped, also the new one itself.
     *
     * @return void
     */
    public function testLimit(): void
    {
        $result = $this->Add([], 0, 'Error', 'error', []);
        $result = $this->Add($result['messages'], $result['lastNumber'], 'Old info', 'info', [], 1);
        $result = $this->Add($result['messages'], $result['lastNumber'], 'New info', 'info', [], 2);
        $result = $this->Add($result['messages'], $result['lastNumber'], 'Task', 'task', [], 3, 3);
        $this->assertSame([2], $result['dropped'], 'Oldest info dropped');
        $this->assertSame([1, 3, 4], array_keys($result['messages']));

        $full = $this->Add([], 0, 'Error 1', 'error', []);
        $full = $this->Add($full['messages'], $full['lastNumber'], 'Error 2', 'error', [], 1);
        $info = $this->Add($full['messages'], $full['lastNumber'], 'Info', 'info', [], 2, 2);
        $this->assertSame(0, $info['number'], 'New info is the least important one');
        $this->assertSame(3, $info['lastNumber'], 'Number is used anyway');
        $this->assertFalse($info['push']);
    }

    /**
     * Cleanup: expiry, maximum age per type, removed sources, end of snooze.
     *
     * @return void
     */
    public function testCleanup(): void
    {
        $day = 86400;
        $messages = [
            1  => $this->Message('error', -30 * $day),
            2  => $this->Message('info', -7 * $day),
            3  => $this->Message('info', -7 * $day + 60),
            4  => $this->Message('event', -3 * $day - 1),
            5  => $this->Message('task', -1, ['expires' => $this->now]),
            6  => $this->Message('task', -1, ['expires' => $this->now + 1]),
            7  => $this->Message('warn', -1, ['source' => 4711]),
            8  => $this->Message('warn', -1, ['source' => 4712]),
            9  => $this->Message('task', -1, ['snooze' => $this->now]),
            10 => $this->Message('task', -1, ['snooze' => $this->now + 60]),
        ];
        $result = MessageList::Cleanup($messages, $this->now, self::MAX_AGE, fn (int $id): bool => $id === 4712);
        $this->assertSame([2, 4, 5, 7], $result['removed']);
        $this->assertSame([9], $result['woken']);
        $this->assertSame(0, $result['messages'][9]['snooze']);
        $this->assertSame($this->now + 60, $result['messages'][10]['snooze']);
    }

    /**
     * Next due time for the timer: minimum of expiry, maximum age and snooze, at most 24 h.
     *
     * @return void
     */
    public function testNextDue(): void
    {
        $this->assertSame(86400, MessageList::NextDue([], $this->now, self::MAX_AGE));
        $this->assertSame(86400, MessageList::NextDue([1 => $this->Message('error', -10)], $this->now, self::MAX_AGE));
        $messages = [
            1  => $this->Message('info', -7 * 86400 + 600),
            2  => $this->Message('task', 0, ['expires' => $this->now + 900]),
            3  => $this->Message('warn', 0, ['snooze' => $this->now + 300]),
        ];
        $this->assertSame(300, MessageList::NextDue($messages, $this->now, self::MAX_AGE));
        unset($messages[3]);
        $this->assertSame(600, MessageList::NextDue($messages, $this->now, self::MAX_AGE));
    }

    /**
     * Filter: valid fields and the invalid ones which must not match anything.
     *
     * @param string $json  Filter
     * @param bool   $valid Expected validity
     *
     * @return void
     */
    // @phpstan-ignore attribute.notFound
    #[DataProvider('filterProvider')]
    public function testParseFilter(string $json, bool $valid): void
    {
        [$filter, $error] = MessageList::ParseFilter($json);
        $this->assertSame($valid, $filter !== null, $error);
    }

    /**
     * Filters for testParseFilter.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function filterProvider(): array
    {
        return [
            'empty'           => ['', true],
            'empty object'    => ['{}', true],
            'number'          => ['{"number":123}', true],
            'number list'     => ['{"number":[123,124]}', true],
            'key'             => ['{"key":"battery"}', true],
            'key as number'   => ['{"key":12345}', true],
            'key list mixed'  => ['{"key":[12345,"battery"]}', true],
            'key as bool'     => ['{"key":true}', false],
            'type list'       => ['{"type":["info","event"]}', true],
            'type number'     => ['{"type":2}', true],
            'combined'        => ['{"type":"event","before":1797900000,"source":12345}', true],
            'all'             => ['{"all":true}', true],
            'broken json'     => ['{"key":', false],
            'list'            => ['[1,2]', false],
            'unknown field'   => ['{"keys":"battery"}', false],
            'unknown type'    => ['{"type":"warning"}', false],
            'number as text'  => ['{"number":"123"}', false],
            'empty list'      => ['{"number":[]}', false],
            'all false'       => ['{"all":false}', false],
            'all combined'    => ['{"all":true,"type":"info"}', false],
        ];
    }

    /**
     * Matching: AND of all fields, empty filter for remove matches nothing.
     *
     * @return void
     */
    public function testMatch(): void
    {
        $messages = [
            1  => $this->Message('info', -100, ['key' => 'a', 'source' => 10]),
            2  => $this->Message('event', -50, ['key' => 'b']),
            3  => $this->Message('event', -10, ['source' => 10]),
        ];
        $match = fn (string $json, bool $remove = false): array => MessageList::Match($messages, (array) MessageList::ParseFilter($json)[0], $remove);
        $this->assertSame([], $match('', true));
        $this->assertSame([1, 2, 3], $match(''));
        $this->assertSame([1, 2, 3], $match('{"all":true}', true));
        $this->assertSame([2, 3], $match('{"type":"event"}'));
        $this->assertSame([2], $match('{"type":"event","before":' . ($this->now - 20) . '}'));
        $this->assertSame([1, 3], $match('{"source":10}'));
        $this->assertSame([3], $match('{"source":10,"type":4}'));
        $this->assertSame([1, 2], $match('{"key":["a","b"]}'));
        $numeric = [7 => $this->Message('warn', 0, ['key' => '12345'])];
        $this->assertSame([7], MessageList::Match($numeric, (array) MessageList::ParseFilter('{"key":12345}')[0], true), 'Integer key matches the key of an option given as integer');
        $this->assertSame([3], $match('{"number":[3,99]}'));
    }

    /**
     * Counts and status ignore snoozed messages.
     *
     * @return void
     */
    public function testCountsAndStatus(): void
    {
        $this->assertSame(-1, MessageList::Status([]));
        $messages = [
            1  => $this->Message('info', 0),
            2  => $this->Message('task', 0),
            3  => $this->Message('warn', 0, ['snooze' => $this->now + 60]),
        ];
        $this->assertSame(['error' => 0, 'warn' => 0, 'event' => 0, 'task' => 1, 'info' => 1], MessageList::Counts($messages));
        $this->assertSame(3, MessageList::Status($messages), 'Task, the warning is snoozed');
        $messages[4] = $this->Message('error', 0);
        $this->assertSame(1, MessageList::Status($messages));
    }

    /**
     * Sort order: by rank, then newest or oldest first.
     *
     * @return void
     */
    public function testSort(): void
    {
        $messages = [
            1  => $this->Message('info', -30),
            2  => $this->Message('error', -20),
            3  => $this->Message('info', -10),
            4  => $this->Message('warn', -40),
        ];
        $this->assertSame([2, 4, 3, 1], MessageList::Sort($messages, true, true));
        $this->assertSame([2, 4, 1, 3], MessageList::Sort($messages, true, false));
        $this->assertSame([3, 2, 1, 4], MessageList::Sort($messages, false, true));
    }

    /**
     * Snooze times (now: Tuesday 22.12.2026 10:00).
     *
     * @return void
     */
    public function testSnoozeTime(): void
    {
        $at = fn (int $hour, int $minute, int $day): int => (int) mktime($hour, $minute, 0, 12, $day, 2026);
        $this->assertSame($this->now + 3600, MessageList::SnoozeTime(MessageList::SNOOZE_MINUTES, 60, 0, 0, $this->now));
        $this->assertSame($this->now + 60, MessageList::SnoozeTime(MessageList::SNOOZE_MINUTES, 0, 0, 0, $this->now), 'At least one minute');
        $this->assertSame($at(18, 0, 22), MessageList::SnoozeTime(MessageList::SNOOZE_TODAY, 0, 18, 0, $this->now));
        $this->assertNull(MessageList::SnoozeTime(MessageList::SNOOZE_TODAY, 0, 9, 0, $this->now), 'Time already passed');
        $this->assertNull(MessageList::SnoozeTime(MessageList::SNOOZE_TODAY, 0, 10, 0, $this->now), 'Now is not later');
        $this->assertSame($at(7, 0, 23), MessageList::SnoozeTime(MessageList::SNOOZE_TOMORROW, 0, 7, 0, $this->now));
        $this->assertSame($at(9, 0, 26), MessageList::SnoozeTime(MessageList::SNOOZE_WEEKDAY + 6, 0, 9, 0, $this->now), 'Saturday');
        $this->assertSame($at(18, 0, 22), MessageList::SnoozeTime(MessageList::SNOOZE_WEEKDAY + 2, 0, 18, 0, $this->now), 'Tuesday, still today');
        $this->assertSame($at(9, 0, 29), MessageList::SnoozeTime(MessageList::SNOOZE_WEEKDAY + 2, 0, 9, 0, $this->now), 'Tuesday, next week');
        $this->assertSame($at(7, 0, 25), MessageList::SnoozeTime(MessageList::SNOOZE_WEEKDAY + 5, 0, 7, 0, $this->now), 'Friday');
        $newYear = (int) mktime(20, 0, 0, 12, 31, 2026);
        $this->assertSame((int) mktime(7, 0, 0, 1, 1, 2027), MessageList::SnoozeTime(MessageList::SNOOZE_TOMORROW, 0, 7, 0, $newYear), 'Tomorrow across the year');
        $this->assertNull(MessageList::SnoozeTime(MessageList::SNOOZE_WEEKDAY + 7, 0, 7, 0, $this->now));
        $this->assertNull(MessageList::SnoozeTime(MessageList::SNOOZE_TOMORROW, 0, 24, 0, $this->now));
    }

    /**
     * Snooze only for the allowed types (default task and warning), wake up, error ends the snooze, key update keeps it.
     *
     * @return void
     */
    public function testSnooze(): void
    {
        $messages = [
            1  => $this->Message('task', 0, ['key' => 'bin']),
            2  => $this->Message('error', 0),
            3  => $this->Message('info', 0),
        ];
        $until = $this->now + 3600;
        $this->assertNull(MessageList::Snooze($messages, 2, $until, $this->now), 'No error');
        $this->assertNull(MessageList::Snooze($messages, 3, $until, $this->now), 'No info');
        $this->assertSame($until, MessageList::Snooze($messages, 3, $until, $this->now, ['info'])[3]['snooze'], 'Info if allowed');
        $this->assertNull(MessageList::Snooze($messages, 1, $until, $this->now, ['info']), 'Task not if not allowed');
        $this->assertNull(MessageList::Snooze($messages, 9, $until, $this->now), 'Unknown number');
        $this->assertNull(MessageList::Snooze($messages, 1, $this->now, $this->now), 'Not in the future');
        $snoozed = MessageList::Snooze($messages, 1, $until, $this->now);
        $this->assertIsArray($snoozed);
        $this->assertSame($until, $snoozed[1]['snooze']);

        $update = $this->Add($snoozed, 3, 'Bin tomorrow', 'task', ['key' => 'bin'], 60);
        $this->assertSame($until, $update['messages'][1]['snooze'], 'Update by key keeps the snooze');
        $error = $this->Add($snoozed, 3, 'Bin overfull', 'error', ['key' => 'bin'], 60);
        $this->assertSame(0, $error['messages'][1]['snooze'], 'Error ends the snooze');

        $woken = MessageList::Wake($snoozed, 1);
        $this->assertIsArray($woken);
        $this->assertSame(0, $woken[1]['snooze']);
        $this->assertNull(MessageList::Wake($woken, 1), 'Not snoozed');
    }

    /**
     * Import of former data: all versions, own numbers win, expired ones are skipped, counter never goes back.
     *
     * @return void
     */
    public function testImport(): void
    {
        $legacy = json_decode((string) json_encode([
            // v8.x
            '9441' => ['timestamp' => $this->now - 600, 'text' => 'Mail arrived', 'expires' => 0, 'removable' => true, 'type' => 4, 'image' => 'Mail', 'open' => -1, 'key' => ''],
            '9439' => ['timestamp' => $this->now - 900, 'text' => 'Batteries low', 'expires' => 0, 'removable' => true, 'type' => 2, 'image' => 'battery-low', 'open' => 12345, 'key' => 'battery'],
            // v7: no key
            '9400' => ['timestamp' => $this->now - 3600, 'text' => 'Update available', 'expires' => 0, 'removable' => false, 'type' => 0, 'image' => 'Download', 'open' => -1],
            // v5: page instead of open, removable as number
            '9300' => ['timestamp' => $this->now - 7200, 'text' => 'Call missed', 'expires' => 0, 'removable' => 1, 'type' => 3, 'image' => '', 'page' => 'x'],
            // expired, empty text, broken entry
            '9350' => ['timestamp' => $this->now - 7200, 'text' => 'Gone', 'expires' => $this->now - 1, 'removable' => true, 'type' => 1, 'image' => 'x'],
            '9351' => ['timestamp' => $this->now - 7200, 'text' => ' ', 'type' => 1],
            '9352' => 'broken',
            // collides with an own message
            '5' => ['timestamp' => $this->now - 60, 'text' => 'Old five', 'type' => 0],
        ]), true);
        $own = [5 => $this->Message('error', 0)];
        $result = MessageList::Import($own, 10, $legacy, 9442, $this->now);

        $this->assertSame([5, 9300, 9400, 9439, 9441], array_keys($result['messages']));
        $this->assertSame([9300, 9400, 9439, 9441], $result['imported']);
        $this->assertSame([5, 9350, 9351], $result['skipped']);
        $this->assertSame(9442, $result['lastNumber']);
        $this->assertSame('error', $result['messages'][5]['type'], 'Own message kept');

        $mail = $result['messages'][9441];
        $this->assertSame('event', $mail['type']);
        $this->assertSame(0, $mail['open'], '-1 means no target');
        $this->assertSame('Mail', $mail['image']);
        $this->assertSame(12345, $result['messages'][9439]['open']);
        $this->assertSame('battery', $result['messages'][9439]['key']);
        $this->assertSame('', $result['messages'][9400]['key']);
        $this->assertSame('task', $result['messages'][9300]['type']);
        $this->assertFalse($result['messages'][9300]['removable'], 'Only true is removable, like the former script');
        $this->assertSame('message', $result['messages'][9300]['image']);

        $this->assertSame(20000, MessageList::Import([], 20000, [], 9442, $this->now)['lastNumber'], 'Higher own counter wins');
        $this->assertSame(9500, MessageList::Import([], 0, ['9500' => ['text' => 'x', 'type' => 0]], 10, $this->now)['lastNumber'], 'Highest number wins');
        $this->assertSame([], MessageList::Import([], 0, 'no array', 0, $this->now)['messages']);
    }

    /**
     * Recognition of the former script, a copy, a bridge and a foreign script.
     *
     * @return void
     */
    public function testDetectScript(): void
    {
        $detect = fn (string $file): array => MessageList::DetectScript((string) file_get_contents(__DIR__ . '/fixtures/' . $file));

        $this->assertSame(['kind' => 'legacy', 'version' => '8.5.20261204', 'hooks' => ['msg'], 'instance' => 0], $detect('legacy-v8.5.txt'));
        $this->assertSame(['kind' => 'legacy', 'version' => '6.0.20251104', 'hooks' => ['msg_garden'], 'instance' => 0], $detect('legacy-copy.txt'));
        $this->assertSame(['kind' => 'bridge', 'version' => '9.0.20261222', 'hooks' => [], 'instance' => 12345], $detect('bridge.txt'));
        $this->assertSame('unknown', $detect('foreign.txt')['kind']);
        $this->assertSame('unknown', MessageList::DetectScript('')['kind']);
    }

    /**
     * The bridge created by the module is recognized as bridge with its instance and version.
     *
     * @return void
     */
    public function testBridge(): void
    {
        $bridge = MessageList::Bridge(43122, '9.0.20261223');
        $this->assertStringStartsWith('<?php', $bridge);
        $this->assertStringNotContainsString('{INSTANCE}', $bridge);
        $this->assertStringNotContainsString('{VERSION}', $bridge);
        $this->assertSame(['kind' => 'bridge', 'version' => '9.0.20261223', 'hooks' => [], 'instance' => 43122], MessageList::DetectScript($bridge));
    }

    /**
     * Plain text: tags and entities from former scripts are removed.
     *
     * @return void
     */
    public function testPlainText(): void
    {
        $this->assertSame('Neue Version 9.1 installiert', MessageList::PlainText('<b>Neue Version 9.1</b> installiert'));
        $this->assertSame('Zeile 1 Zeile 2', MessageList::PlainText("Zeile 1<br>\nZeile 2"));
        $this->assertSame('Tür & Fenster "offen"', MessageList::PlainText('T&uuml;r &amp; Fenster &quot;offen&quot;'));
        $this->assertSame('5 < 7', MessageList::PlainText('5 &lt; 7'));
    }

    /**
     * Icon names: former Symcon names are mapped, Font Awesome names stay, unknown ones become the default.
     *
     * @return void
     */
    public function testIconName(): void
    {
        $this->assertSame('envelope', MessageList::IconName('Mail'));
        $this->assertSame('window-frame-open', MessageList::IconName('Window-0'));
        $this->assertSame('battery-low', MessageList::IconName('battery-low'));
        $this->assertSame('message', MessageList::IconName('Unknown'));
        $this->assertSame('message', MessageList::IconName(''));
        $this->assertSame('message', MessageList::IconName('<svg>'));
    }

    /**
     * Snooze times from the list property: at most 5 rows, caption cut, inactive without caption.
     *
     * @return void
     */
    public function testParseSnoozeTimes(): void
    {
        $time = (string) json_encode(['hour' => 18, 'minute' => 30, 'second' => 0]);
        $rows = [
            ['Active' => true, 'Caption' => 'Heute Abend', 'When' => 1, 'Minutes' => 60, 'Time' => $time],
            ['Active' => true, 'Caption' => 'A very long caption text', 'When' => 0, 'Minutes' => 0, 'Time' => $time],
            ['Active' => true, 'Caption' => ' ', 'When' => 2, 'Minutes' => 60, 'Time' => $time],
            ['Active' => false, 'Caption' => 'Off', 'When' => 2, 'Minutes' => 60, 'Time' => 'broken'],
            ['Active' => true, 'Caption' => 'Five', 'When' => 16, 'Minutes' => 60, 'Time' => $time],
            ['Active' => true, 'Caption' => 'Six', 'When' => 0, 'Minutes' => 60, 'Time' => $time],
        ];
        $times = MessageList::ParseSnoozeTimes((string) json_encode($rows));
        $this->assertCount(5, $times);
        $this->assertSame(['active' => true, 'caption' => 'Heute Abend', 'when' => 1, 'minutes' => 60, 'hour' => 18, 'minute' => 30], $times[0]);
        $this->assertSame('A very long capt', $times[1]['caption']);
        $this->assertSame(1, $times[1]['minutes'], 'At least one minute');
        $this->assertFalse($times[2]['active'], 'No caption, no button');
        $this->assertFalse($times[3]['active']);
        $this->assertSame(0, $times[3]['hour'], 'Broken time');
        $this->assertSame([], MessageList::ParseSnoozeTimes('broken'));
    }

    /**
     * Encode/decode keep the numbers, also for an empty list.
     *
     * @return void
     */
    public function testEncodeDecode(): void
    {
        $this->assertSame('{}', MessageList::Encode([]));
        $this->assertSame([], MessageList::Decode('{}'));
        $this->assertSame([], MessageList::Decode('broken'));
        $messages = [7 => $this->Message('info', 0), 3 => $this->Message('task', 0)];
        $this->assertSame([3, 7], array_keys(MessageList::Decode(MessageList::Encode($messages))));
    }

    /**
     * Notifications are done when the message is removed or just snoozed or gets another notification.
     *
     * @return void
     */
    public function testDetachNotifications(): void
    {
        $before = [
            1 => ['snooze' => 0, 'notification' => 11, 'visu' => 5],
            2 => ['snooze' => 0, 'notification' => 12, 'visu' => 5],
            3 => ['snooze' => 0, 'notification' => 13, 'visu' => 5],
            4 => ['snooze' => 0, 'notification' => 14, 'visu' => 5],
            5 => ['snooze' => 0],
            6 => ['snooze' => 99, 'notification' => 16, 'visu' => 5],
        ];
        $after = $before;
        unset($after[1], $after[5]);
        $after[2]['snooze'] = 99;
        $after[3]['notification'] = 23;
        $result = MessageList::DetachNotifications($before, $after);
        $this->assertSame([11 => 5, 12 => 5, 13 => 5], $result['notifications'], 'Removed, snoozed, replaced');
        $this->assertSame(0, $result['messages'][2]['notification'], 'Snoozed message has none any more');
        $this->assertSame(23, $result['messages'][3]['notification']);
        $this->assertSame(14, $result['messages'][4]['notification'], 'Unchanged');
        $this->assertSame(16, $result['messages'][6]['notification'], 'Sent while snoozed');
    }

    /**
     * Notification sent by the caller: no own push, an update without one keeps it.
     *
     * @return void
     */
    public function testOwnNotification(): void
    {
        $first = $this->Add([], 0, 'Mail', 'event', ['key' => 'mail', 'push' => true, 'notification' => 77]);
        $this->assertFalse($first['push'], 'No second notification');
        $this->assertSame(77, $first['messages'][1]['notification']);
        $update = $this->Add($first['messages'], 1, 'Mail again', 'event', ['key' => 'mail']);
        $this->assertSame(77, $update['messages'][1]['notification']);
        [$options] = MessageList::ParseOptions('{"notification":false}', $this->now);
        $this->assertSame(0, $options['notification'], 'Sending failed');
    }

    /**
     * Adds a message with parsed options.
     *
     * @param array<int, array<string, mixed>> $messages   Messages
     * @param int                              $lastNumber Last number
     * @param string                           $text       Text
     * @param string                           $type       Type
     * @param array<string, mixed>             $options    Options
     * @param int                              $offset     Seconds after $now
     * @param int                              $max        Maximum number of messages
     *
     * @return array{messages: array<int, array<string, mixed>>, lastNumber: int, number: int, isNew: bool, push: bool, dropped: int[]}
     */
    private function Add(array $messages, int $lastNumber, string $text, string $type, array $options, int $offset = 0, int $max = 200): array
    {
        [$parsed] = MessageList::ParseOptions((string) json_encode($options), $this->now + $offset);
        $this->assertIsArray($parsed);
        return MessageList::Add($messages, $lastNumber, $text, $type, $parsed, $this->now + $offset, $max);
    }

    /**
     * Builds a stored message.
     *
     * @param string               $type   Type
     * @param int                  $offset Timestamp relative to $now
     * @param array<string, mixed> $fields Fields to override
     *
     * @return array<string, mixed> Message
     */
    private function Message(string $type, int $offset, array $fields = []): array
    {
        $timestamp = $this->now + $offset;
        return array_merge([
            'timestamp' => $timestamp, 'text' => 'Text', 'type' => $type, 'expires' => 0, 'removable' => true, 'image' => 'message',
            'open'      => 0, 'key' => '', 'source' => 0, 'count' => 1, 'first' => $timestamp, 'push' => false, 'snooze' => 0,
        ], $fields);
    }
}
