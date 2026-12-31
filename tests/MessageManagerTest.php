<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

include_once getenv('IPS_STUBS_PATH') . '/autoload.php';

/**
 * Stand-in for the function of the Visu Toolkit (the stubs do not load it), result set by the test.
 *
 * @param int $InstanceID Instance ID
 *
 * @return string JSON of the colors
 */
function WWXVT_GetColors(int $InstanceID): string
{
    return (string) ($GLOBALS['wwxvtColors'] ?? '');
}

if (!function_exists('VISU_DeleteNotification')) {
    /**
     * Stand-in for the function of the tile visualization (missing in the stubs), records the calls.
     *
     * @param int $InstanceID     Instance ID
     * @param int $NotificationID Notification ID
     *
     * @return bool Deleted
     */
    function VISU_DeleteNotification(int $InstanceID, int $NotificationID): bool
    {
        $GLOBALS['deletedNotifications'][] = [$InstanceID, $NotificationID];
        return true;
    }
}

/**
 * Tests the public functions of the Message Manager in the kernel of the stubs.
 */
class MessageManagerTest extends TestCase
{
    /** Module ID */
    private string $module = '';

    /**
     * Loads the library into the kernel of the stubs.
     *
     * @return void
     */
    protected function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        $this->module = json_decode((string) file_get_contents(__DIR__ . '/../MessageManager/module.json'), true)['id'];
        parent::setUp();
    }

    /**
     * Add, update by key, count, get and remove.
     *
     * @return void
     */
    public function testFunctions(): void
    {
        $id = IPS_CreateInstance($this->module);
        $battery = WWXMM_AddMessage($id, '3 batteries low', 'warn', '{"key":"battery","removable":true}');
        $mail = WWXMM_AddMessage($id, 'Mail arrived', '4', '');
        $this->assertSame(1, $battery);
        $this->assertSame(2, $mail);
        $this->assertSame(1, WWXMM_AddMessage($id, '2 batteries low', 'warn', '{"key":"battery"}'), 'Same number for the key');
        $this->assertSame(0, WWXMM_AddMessage($id, '  ', 'info', ''), 'Empty text');
        $this->assertSame(0, WWXMM_AddMessage($id, 'Text', 'info', '{broken'), 'Invalid options');
        $this->assertSame(3, WWXMM_AddMessage($id, 'Strange type', 'warning', ''), 'Unknown type becomes info');

        $messages = json_decode(WWXMM_ListMessages($id, ''), true);
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($messages)));
        $this->assertSame('2 batteries low', $messages[1]['text']);
        $this->assertSame('event', $messages[2]['type']);
        $this->assertSame('info', $messages[3]['type']);

        $this->assertSame(3, WWXMM_CountMessages($id, ''));
        $this->assertSame(1, WWXMM_CountMessages($id, '{"key":"battery"}'));
        $this->assertSame(2, WWXMM_CountMessages($id, '{"type":["warn","event"]}'));
        $this->assertSame(0, WWXMM_CountMessages($id, '{"kye":"battery"}'), 'Typo matches nothing');
        $this->assertSame('{}', WWXMM_ListMessages($id, '{"kye":"battery"}'));

        $this->assertSame(0, WWXMM_RemoveMessages($id, ''), 'Empty filter removes nothing');
        $this->assertSame(0, WWXMM_RemoveMessages($id, '{"type":"wrong"}'), 'Invalid filter removes nothing');
        $this->assertSame(1, WWXMM_RemoveMessages($id, '{"key":"battery"}'));
        $this->assertSame(0, WWXMM_RemoveMessages($id, '{"number":1}'), 'Already removed is no error');
        $this->assertSame(2, WWXMM_CountMessages($id, ''));
    }

    /**
     * The number never starts again, also after removing all messages.
     *
     * @return void
     */
    public function testCounterAfterClear(): void
    {
        $id = IPS_CreateInstance($this->module);
        WWXMM_AddMessage($id, 'One', 'info', '');
        WWXMM_AddMessage($id, 'Two', 'info', '');
        $this->assertSame(2, WWXMM_RemoveMessages($id, '{"all":true}'));
        $this->assertSame(0, WWXMM_CountMessages($id, ''));
        $this->assertSame(3, WWXMM_AddMessage($id, 'Three', 'info', ''));
    }

    /**
     * Status variables follow the messages, counters only on request.
     *
     * @return void
     */
    public function testVariables(): void
    {
        $id = IPS_CreateInstance($this->module);
        $count = IPS_GetObjectIDByIdent('Count', $id);
        $status = IPS_GetObjectIDByIdent('Status', $id);
        $this->assertSame(0, GetValueInteger($count));
        $this->assertSame(-1, GetValueInteger($status));
        $this->assertFalse(@IPS_GetObjectIDByIdent('CountError', $id), 'No counters by default');

        WWXMM_AddMessage($id, 'Info', 'info', '');
        WWXMM_AddMessage($id, 'Warning', 'warn', '');
        $this->assertSame(2, GetValueInteger($count));
        $this->assertSame(2, GetValueInteger($status), 'Warning');
        WWXMM_RemoveMessages($id, '{"type":"warn"}');
        $this->assertSame(0, GetValueInteger($status), 'Info');

        IPS_SetProperty($id, 'CreateCounters', true);
        IPS_ApplyChanges($id);
        $this->assertSame(1, GetValueInteger(IPS_GetObjectIDByIdent('CountInfo', $id)));
        $this->assertSame(0, GetValueInteger(IPS_GetObjectIDByIdent('CountError', $id)));

        IPS_SetProperty($id, 'CreateCounters', false);
        IPS_ApplyChanges($id);
        $this->assertFalse(@IPS_GetObjectIDByIdent('CountInfo', $id), 'Counters removed again');
    }

    /**
     * The timer runs only while messages exist and at most one day.
     *
     * @return void
     */
    public function testTimer(): void
    {
        $id = IPS_CreateInstance($this->module);
        $interface = IPS\InstanceManager::getInstanceInterface($id);
        $this->assertSame(0, $this->TimerInterval($id));
        WWXMM_AddMessage($id, 'Error', 'error', '');
        $this->assertSame(86400000, $this->TimerInterval($id));
        WWXMM_AddMessage($id, 'Soon gone', 'task', (string) json_encode(['expires' => time() + 120]));
        $this->assertLessThanOrEqual(120000, $this->TimerInterval($id));
        $this->assertGreaterThan(110000, $this->TimerInterval($id));
        $interface->RequestAction('RemoveAll', 0);
        $this->assertSame(0, $this->TimerInterval($id));
    }

    /**
     * Tile actions: confirm only removable messages.
     *
     * @return void
     */
    public function testConfirm(): void
    {
        $id = IPS_CreateInstance($this->module);
        $tile = IPS\InstanceManager::getInstanceInterface($id);
        $fixed = WWXMM_AddMessage($id, 'Fixed', 'info', '');
        $removable = WWXMM_AddMessage($id, 'Removable', 'task', '{"removable":true,"key":"bin"}');

        $tile->RequestAction('Confirm', $fixed);
        $this->assertSame(1, WWXMM_CountMessages($id, '{"number":' . $fixed . '}'), 'Not removable');
        $tile->RequestAction('Confirm', $removable);
        $this->assertSame(0, WWXMM_CountMessages($id, '{"number":' . $removable . '}'));

        // 'Undo' is up to the tile (it confirms afterwards), the module removes at once
        IPS_SetProperty($id, 'UndoConfirm', true);
        IPS_ApplyChanges($id);
        $again = WWXMM_AddMessage($id, 'Removable', 'task', '{"removable":true,"key":"bin"}');
        $tile->RequestAction('Confirm', $again);
        $this->assertSame([$fixed], array_map('intval', array_keys(json_decode(WWXMM_ListMessages($id, ''), true))));
    }

    /**
     * Tile actions: snooze only task/warning with a valid row, the module calculates the time; wake up.
     *
     * @return void
     */
    public function testSnoozeAndWake(): void
    {
        $id = IPS_CreateInstance($this->module);
        $tile = IPS\InstanceManager::getInstanceInterface($id);
        $task = WWXMM_AddMessage($id, 'Task', 'task', '');
        $error = WWXMM_AddMessage($id, 'Error', 'error', '');
        $snooze = fn (int $number, int $index): string => (string) json_encode(['number' => $number, 'index' => $index]);

        $tile->RequestAction('Snooze', $snooze($error, 0));
        $tile->RequestAction('Snooze', $snooze($task, 9));
        $tile->RequestAction('Snooze', 'broken');
        $this->assertSame(0, $this->Message($id, $task)['snooze'] + $this->Message($id, $error)['snooze'], 'Nothing snoozed');

        $before = time();
        $tile->RequestAction('Snooze', $snooze($task, 0));
        $until = $this->Message($id, $task)['snooze'];
        $this->assertGreaterThanOrEqual($before + 3600, $until, 'Default row 0: in 60 minutes');
        $this->assertLessThanOrEqual(time() + 3600, $until);
        $this->assertSame(1, GetValueInteger(IPS_GetObjectIDByIdent('Count', $id)), 'Snoozed message not counted');
        $this->assertSame(2, WWXMM_CountMessages($id, ''), 'But still in the list');
        $this->assertLessThanOrEqual(3600000, $this->TimerInterval($id), 'Timer for the return');

        $tile->RequestAction('Wake', $task);
        $this->assertSame(0, $this->Message($id, $task)['snooze']);
        $this->assertSame(2, GetValueInteger(IPS_GetObjectIDByIdent('Count', $id)));

        // Types are configurable: error allowed, task no longer
        IPS_SetProperty($id, 'SnoozeError', true);
        IPS_SetProperty($id, 'SnoozeTask', false);
        IPS_ApplyChanges($id);
        $tile->RequestAction('Snooze', $snooze($task, 0));
        $tile->RequestAction('Snooze', $snooze($error, 0));
        $this->assertSame(0, $this->Message($id, $task)['snooze'], 'Task not allowed');
        $this->assertGreaterThan(0, $this->Message($id, $error)['snooze'], 'Error allowed');
        $tile->RequestAction('Wake', $error);
        IPS_SetProperty($id, 'SnoozeTask', true);

        IPS_SetProperty($id, 'ShowSnooze', false);
        IPS_ApplyChanges($id);
        $tile->RequestAction('Snooze', $snooze($task, 0));
        $this->assertSame(0, $this->Message($id, $task)['snooze'], 'Snooze switched off');
    }

    /**
     * Data of the tile: order, fields, settings and active snooze times.
     *
     * @return void
     */
    public function testTileData(): void
    {
        $id = IPS_CreateInstance($this->module);
        $tile = IPS\InstanceManager::getInstanceInterface($id);
        WWXMM_AddMessage($id, 'Info', 'info', '{"image":"Mail"}');
        WWXMM_AddMessage($id, '<b>Error</b>', 'error', (string) json_encode(['open' => 999999, 'removable' => true]));
        $html = $tile->GetVisualizationTile();
        $this->assertSame(1, preg_match('/.*handleMessage\((.*)\);<\/script>$/s', $html, $match));
        $data = json_decode(json_decode($match[1]), true);

        $this->assertSame($id, $data['id']);
        $this->assertSame(['icons' => true, 'filter' => true, 'news' => 1, 'snooze' => true, 'snoozeTypes' => ['warn', 'task'], 'snoozeButton' => 0, 'undo' => 0], $data['settings']);
        $this->assertCount(4, $data['snooze']);
        $this->assertSame(['i' => 0, 'c' => '1 hr.', 'w' => 0, 'm' => 60, 'h' => 9, 'mi' => 0], $data['snooze'][0]);
        $this->assertSame(['error', 'info'], array_column($data['messages'], 'type'), 'Error first');
        $error = $data['messages'][0];
        $this->assertSame('Error', $error['text'], 'Markup removed, the tile shows plain text');
        $this->assertSame(0, $error['open'], 'Target does not exist');
        $this->assertTrue($error['ok']);
        $this->assertSame('envelope', $data['messages'][1]['image'], 'Former icon name mapped');
        $this->assertSame('', $error['src'], 'No source');

        // The sending instance: its name for the tooltip, the icon opens it without own target
        $sender = IPS_CreateInstance($this->module);
        IPS_SetName($sender, 'Front door');
        WWXMM_AddMessage($id, 'Open', 'warn', (string) json_encode(['source' => $sender]));
        $html = $tile->GetVisualizationTile();
        preg_match('/.*handleMessage\((.*)\);<\/script>$/s', $html, $match);
        $warn = array_values(array_filter(json_decode(json_decode($match[1]), true)['messages'], fn (array $m): bool => $m['type'] === 'warn'))[0];
        $this->assertSame('Front door', $warn['src']);
        $this->assertSame($sender, $warn['open']);
        WWXMM_RemoveMessages($id, '{"type":"warn"}');

        // The tile asks for the current state when it becomes visible again
        $tile->RequestAction('Refresh', 0);
        $this->assertCount(2, json_decode(WWXMM_ListMessages($id, ''), true), 'Refresh changes nothing');
    }

    /**
     * Undo time of the tile: seconds within 1..5, 0 if undo is off.
     *
     * @return void
     */
    public function testUndoTime(): void
    {
        $id = IPS_CreateInstance($this->module);
        $tile = IPS\InstanceManager::getInstanceInterface($id);
        $undo = function () use ($tile): int
        {
            preg_match('/.*handleMessage\((.*)\);<\/script>$/s', $tile->GetVisualizationTile(), $match);
            return json_decode(json_decode($match[1]), true)['settings']['undo'];
        };
        $enabled = function () use ($tile): bool
        {
            $find = function (array $items) use (&$find): ?array
            {
                foreach ($items as $item) {
                    if (($item['name'] ?? '') === 'UndoTime') {
                        return $item;
                    }
                    if (isset($item['items']) && ($found = $find($item['items'])) !== null) {
                        return $found;
                    }
                }
                return null;
            };
            return $find(json_decode($tile->GetConfigurationForm(), true)['elements'])['enabled'];
        };
        $this->assertSame(0, $undo(), 'Off by default');
        $this->assertFalse($enabled(), 'Duration disabled in the form');
        IPS_SetProperty($id, 'UndoConfirm', true);
        IPS_ApplyChanges($id);
        $this->assertSame(5, $undo(), 'Default 5 seconds');
        $this->assertTrue($enabled(), 'Duration enabled in the form');
        IPS_SetProperty($id, 'UndoTime', 3);
        IPS_ApplyChanges($id);
        $this->assertSame(3, $undo());
        IPS_SetProperty($id, 'UndoTime', 9);
        IPS_ApplyChanges($id);
        $this->assertSame(5, $undo(), 'At most 5');
        IPS_SetProperty($id, 'UndoTime', 0);
        IPS_ApplyChanges($id);
        $this->assertSame(1, $undo(), 'At least 1');
    }

    /**
     * Two instances keep their own messages and numbers.
     *
     * @return void
     */
    public function testTwoInstances(): void
    {
        $first = IPS_CreateInstance($this->module);
        $second = IPS_CreateInstance($this->module);
        $this->assertSame(1, WWXMM_AddMessage($first, 'First A', 'info', '{"key":"same"}'));
        $this->assertSame(2, WWXMM_AddMessage($first, 'First B', 'info', ''));
        $this->assertSame(1, WWXMM_AddMessage($second, 'Second A', 'error', '{"key":"same"}'), 'Same key in another instance');
        $this->assertSame(2, WWXMM_CountMessages($first, ''));
        $this->assertSame(1, WWXMM_CountMessages($second, ''));
        $this->assertSame(1, WWXMM_RemoveMessages($second, '{"all":true}'));
        $this->assertSame(2, WWXMM_CountMessages($first, ''), 'First instance untouched');
    }

    /**
     * Takeover of the former script: import, numbers continue, script becomes the bridge.
     *
     * @return void
     */
    public function testTakeOver(): void
    {
        $id = IPS_CreateInstance($this->module);
        $this->assertSame(1, WWXMM_AddMessage($id, 'Own message', 'info', ''));
        $now = time();
        $legacy = [
            '1'    => ['timestamp' => $now - 60, 'text' => 'Same number as own', 'type' => 0, 'expires' => 0, 'removable' => true, 'image' => 'message', 'open' => -1],
            '9440' => ['timestamp' => $now - 120, 'text' => 'Old task', 'type' => 3, 'expires' => 0, 'removable' => true, 'image' => 'Gear', 'open' => -1, 'key' => 'task'],
            '9441' => ['timestamp' => $now - 300, 'text' => 'Expired', 'type' => 4, 'expires' => $now - 10, 'removable' => false, 'image' => 'message', 'open' => -1],
        ];
        $script = $this->LegacyScript((string) file_get_contents(__DIR__ . '/fixtures/legacy-v8.5.txt'), (string) json_encode($legacy), 9441);

        IPS_RequestAction($id, 'LegacyCheck', $script);
        IPS_RequestAction($id, 'LegacyTakeOver', $script);

        $detect = Wilkware\MessageManager\MessageList::DetectScript(IPS_GetScriptContent($script));
        $this->assertSame('bridge', $detect['kind']);
        $this->assertSame($id, $detect['instance']);
        $this->assertStringStartsWith('9.1.', $detect['version']);
        $messages = json_decode(WWXMM_ListMessages($id, ''), true);
        $this->assertSame([1, 9440], array_map('intval', array_keys($messages)), 'Own number wins, expired skipped');
        $this->assertSame('Own message', $messages[1]['text']);
        $this->assertSame('task', $messages[9440]['type']);
        $this->assertSame(9442, WWXMM_AddMessage($id, 'Next', 'info', ''), 'Number continues');

        // A bridge is not taken over again
        IPS_RequestAction($id, 'LegacyTakeOver', $script);
        $this->assertSame(3, WWXMM_CountMessages($id, ''));

        // A foreign script stays untouched
        $foreign = $this->LegacyScript('<?php echo 1;', '{}', 0);
        IPS_RequestAction($id, 'LegacyTakeOver', $foreign);
        $this->assertSame('<?php echo 1;', IPS_GetScriptContent($foreign));
    }

    /**
     * An outdated bridge to this instance is replaced, others stay untouched; messages are kept.
     *
     * @return void
     */
    public function testUpdateBridge(): void
    {
        $id = IPS_CreateInstance($this->module);
        $number = WWXMM_AddMessage($id, 'Stays', 'info', '');
        $bridge = fn (int $instance, string $version): string => Wilkware\MessageManager\MessageList::Bridge($instance, $version);
        $script = IPS_CreateScript(0);
        IPS_SetScriptContent($script, str_replace(", 'notification'", '', $bridge($id, '9.0.20261222')));

        IPS_RequestAction($id, 'LegacyCheck', $script);
        $this->assertStringNotContainsString("'notification'", IPS_GetScriptContent($script), 'Check reads only');
        IPS_RequestAction($id, 'LegacyTakeOver', $script);
        $this->assertStringContainsString("'notification'", IPS_GetScriptContent($script));
        $this->assertStringContainsString('# Version:  9.1.', IPS_GetScriptContent($script));
        $this->assertSame($id, Wilkware\MessageManager\MessageList::DetectScript(IPS_GetScriptContent($script))['instance']);
        $this->assertSame([$number], array_map('intval', array_keys(json_decode(WWXMM_ListMessages($id, ''), true))));

        // Current version (any build) and bridges of another instance
        foreach ([$bridge($id, '9.1.1'), $bridge($id + 1, '9.0.1')] as $content) {
            IPS_SetScriptContent($script, $content);
            IPS_RequestAction($id, 'LegacyTakeOver', $script);
            $this->assertSame($content, IPS_GetScriptContent($script));
        }
    }

    /**
     * The bridge forwards the actions of the former script.
     *
     * @return void
     */
    public function testBridgeActions(): void
    {
        $id = IPS_CreateInstance($this->module);
        // The stubs run the script text via eval, where declare must not appear
        $bridge = str_replace('declare(strict_types=1);', '', Wilkware\MessageManager\MessageList::Bridge($id, '9.0.1'));
        $run = fn (array $parameters): string => IPS_RunScriptTextWaitEx($bridge, ['SENDER' => 'RunScript'] + $parameters);

        $number = (int) $run(['action' => 'add', 'text' => 'Via bridge', 'type' => 3, 'key' => 'k', 'removable' => true, 'open' => -1]);
        $this->assertSame(1, $number);
        $this->assertSame('task', $this->Message($id, 1)['type'], 'Type number 3 = task');
        $this->assertSame($number, (int) $run(['action' => 'add', 'text' => 'Updated', 'type' => 'task', 'key' => 'k']), 'Same key, same number');
        $this->assertSame('2', $run(['action' => 'add', 'text' => 'Error', 'type' => 'error']));
        $this->assertSame('1', $run(['action' => 'count', 'key' => 'k']));
        $this->assertSame('1', $run(['action' => 'count', 'type' => 1]));
        $this->assertSame('2', $run(['action' => 'count']));
        $this->assertSame('error', $run(['action' => 'status']));
        $this->assertSame('1', $run(['action' => 'remove', 'number' => $number]));
        $this->assertSame('0', $run(['action' => 'remove', 'number' => $number]), 'Already removed');
        $this->assertSame('1', $run(['action' => 'removeType', 'type' => 'error']));
        $this->assertSame('none', $run(['action' => 'status']));
        $this->assertSame('3', $run(['action' => 'add', 'text' => 'Again', 'type' => 'info']), 'Number never starts again');
        $this->assertSame('1', $run(['action' => 'clear']));
        $this->assertSame('0', $run(['action' => 'count']));
        $this->assertSame('1', $run(['action' => 'render']));
        $this->assertSame('0', $run(['action' => 'unknown']));
        $this->assertSame('', IPS_RunScriptTextWaitEx($bridge, ['SENDER' => 'WebHook', 'action' => 'clear']), 'Other senders are ignored');
    }

    /**
     * Colors of the Visu Toolkit: only valid roles, contrast within 0.5..0.9, own colors without or with a broken toolkit.
     *
     * @return void
     */
    public function testToolkitColors(): void
    {
        $id = IPS_CreateInstance($this->module);
        $toolkit = IPS_CreateInstance($this->module);
        $colors = fn (): mixed => $this->TileData($id)['colors'];
        $this->assertNull($colors(), 'No toolkit selected');

        IPS_SetProperty($id, 'InstanceToolkit', $toolkit);
        IPS_ApplyChanges($id);
        $GLOBALS['wwxvtColors'] = (string) json_encode([
            'version'  => 1,
            'palette'  => ['brown' => '#A75406'],
            'roles'    => ['error' => '#E53935', 'info' => '#A75406', 'task' => 'blue', 'neutral' => '#999A9C'],
            'contrast' => 0.95,
        ]);
        $this->assertSame(['roles' => ['error' => '#E53935', 'info' => '#A75406'], 'contrast' => 0.9], $colors(), 'Invalid and unused roles dropped, contrast clamped');

        $GLOBALS['wwxvtColors'] = '{"version":0}';
        $this->assertNull($colors(), 'Unknown format');
        $GLOBALS['wwxvtColors'] = 'broken';
        $this->assertNull($colors(), 'Invalid JSON');
        unset($GLOBALS['wwxvtColors']);
    }

    /**
     * The notification is deleted together with its message (confirm, remove, snooze), only if switched on.
     *
     * @return void
     */
    public function testRemoveNotification(): void
    {
        $visu = $this->TileVisu();
        $id = IPS_CreateInstance($this->module);
        IPS_SetProperty($id, 'InstanceVisualization', $visu);
        IPS_ApplyChanges($id);
        $tile = IPS\InstanceManager::getInstanceInterface($id);
        $deleted = function (): array
        {
            $calls = $GLOBALS['deletedNotifications'] ?? [];
            $GLOBALS['deletedNotifications'] = [];
            return $calls;
        };
        $deleted();

        $first = WWXMM_AddMessage($id, 'Confirm', 'warn', '{"push":true,"removable":true}');
        $second = WWXMM_AddMessage($id, 'Remove', 'warn', '{"push":true}');
        $third = WWXMM_AddMessage($id, 'Snooze', 'warn', '{"push":true}');
        $plain = WWXMM_AddMessage($id, 'Without push', 'warn', '{"removable":true}');
        $own = WWXMM_AddMessage($id, 'Own', 'warn', '{"notification":4711,"push":true}');
        $this->assertSame([1, 2, 3, 0, 4711], array_map(fn (int $n): int => $this->Message($id, $n)['notification'], [$first, $second, $third, $plain, $own]));
        $both = array_column($this->TileData($id)['messages'], 'both', 'n');
        ksort($both);
        $this->assertSame([$first => true, $second => true, $third => true, $plain => false, $own => true], $both, 'Double check mark');
        $this->assertSame([], $deleted());

        $tile->RequestAction('Confirm', $first);
        $this->assertSame([[$visu, 1]], $deleted());
        WWXMM_RemoveMessages($id, '{"number":' . $second . '}');
        $this->assertSame([[$visu, 2]], $deleted());
        $tile->RequestAction('Snooze', (string) json_encode(['number' => $third, 'index' => 0]));
        $this->assertSame([[$visu, 3]], $deleted());
        $this->assertSame(0, $this->Message($id, $third)['notification']);
        $tile->RequestAction('Confirm', $plain);
        $this->assertSame([], $deleted(), 'No notification');
        WWXMM_RemoveMessages($id, '{"all":true}');
        $this->assertSame([[$visu, 4711]], $deleted(), 'Sent by the caller');

        IPS_SetProperty($id, 'RemoveNotification', false);
        IPS_ApplyChanges($id);
        $off = WWXMM_AddMessage($id, 'Off', 'warn', '{"push":true,"removable":true}');
        $this->assertFalse($this->TileData($id)['messages'][0]['both']);
        $tile->RequestAction('Confirm', $off);
        $this->assertSame([], $deleted(), 'Switched off');
    }

    /**
     * Creates a tile visualization of the stubs.
     *
     * @return int Instance ID
     */
    private function TileVisu(): int
    {
        $folder = getenv('IPS_STUBS_PATH') . '/CoreStubs/Tile Visualization';
        IPS\ModuleLoader::loadSingleModule($folder, '{00000000-0000-0000-0000-000000000000}');
        return IPS_CreateInstance(json_decode((string) file_get_contents($folder . '/module.json'), true)['id']);
    }

    /**
     * Data the tile gets on loading.
     *
     * @param int $id Instance ID
     *
     * @return array<string, mixed> Decoded update message
     */
    private function TileData(int $id): array
    {
        $html = IPS\InstanceManager::getInstanceInterface($id)->GetVisualizationTile();
        preg_match('/.*handleMessage\((.*)\);<\/script>$/s', $html, $match);
        return json_decode(json_decode($match[1]), true);
    }

    /**
     * Creates a script with the data variables of the former script below it.
     *
     * @param string $content Script content
     * @param string $data    Content of "Daten"
     * @param int    $last    Value of "Meldungsnummer"
     *
     * @return int Script ID
     */
    private function LegacyScript(string $content, string $data, int $last): int
    {
        $script = IPS_CreateScript(0);
        IPS_SetScriptContent($script, $content);
        $dataID = IPS_CreateVariable(VARIABLETYPE_STRING);
        IPS_SetParent($dataID, $script);
        IPS_SetName($dataID, 'Daten');
        SetValueString($dataID, $data);
        $numberID = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        IPS_SetParent($numberID, $script);
        IPS_SetName($numberID, 'Meldungsnummer');
        SetValueInteger($numberID, $last);
        return $script;
    }

    /**
     * Interval of the cleanup timer.
     *
     * @param int $id Instance ID
     *
     * @return int Milliseconds
     */
    private function TimerInterval(int $id): int
    {
        $interface = IPS\InstanceManager::getInstanceInterface($id);
        return (int) (new ReflectionMethod($interface, 'GetTimerInterval'))->invoke($interface, 'CleanupTimer');
    }

    /**
     * Reads one message.
     *
     * @param int $id     Instance ID
     * @param int $number Message number
     *
     * @return array<string, mixed> Message
     */
    private function Message(int $id, int $number): array
    {
        return json_decode(WWXMM_ListMessages($id, '{"number":' . $number . '}'), true)[$number];
    }
}
