<?php

declare(strict_types=1);

/** General functions */
require_once __DIR__ . '/../libs/_traits.php';

/** Namespaced traits */
use Wilkware\MessageManager\DebugHelper;
use Wilkware\MessageManager\FormHelper;
use Wilkware\MessageManager\MessageList;
use Wilkware\MessageManager\VariableHelper;

/**
 * Class MessageManager
 *
 * Collects messages from scripts and modules and shows them in a tile of the visualization.
 */
class MessageManager extends IPSModuleStrict
{
    // -------------------------------------------------------------------------
    // Traits
    // -------------------------------------------------------------------------

    use DebugHelper;
    use FormHelper;
    use VariableHelper;

    // -------------------------------------------------------------------------
    // Constants
    // -------------------------------------------------------------------------

    /** Timeout of the semaphore in milliseconds */
    private const LOCK_TIMEOUT = 2000;

    /** Module ID of the tile visualization */
    private const TILE_VISU_MODULE = '{B5B875BB-9B76-45FD-4E67-2607E45B3AC4}';

    /** Roles of the Visu Toolkit used by the tile (message types, filter 'All', empty list) */
    private const TOOLKIT_ROLES = ['error', 'warning', 'event', 'task', 'info', 'all', 'ok'];

    /** Messages of the Visu Toolkit instance after which the tile reads the colors again */
    private const TOOLKIT_MESSAGES = [IM_CHANGESETTINGS, IM_CHANGESTATUS, OM_UNREGISTER];

    /** Status: the selected visualization is not a tile visualization */
    private const STATUS_NO_TILE_VISU = 201;

    /** Range of the time the tile shows 'Undo' before it confirms (seconds, property UndoTime) */
    private const UNDO_TIME_MIN = 1;
    private const UNDO_TIME_MAX = 5;

    /** Mark of new messages in the tile (property MarkNew) */
    private const MARK_NEW_OFF = 0;
    private const MARK_NEW_CONFIRM = 1;        // until tapped (message or footer)
    private const MARK_NEW_LEAVE = 2;          // until leaving the tile (or tapped)

    /** Clock button of 'Later' in the tile (property SnoozeButton) */
    private const SNOOZE_BUTTON_AUTO = 0;      // visible on wide tiles, on narrow ones after tapping the message
    private const SNOOZE_BUTTON_ALWAYS = 1;
    private const SNOOZE_BUTTON_TAP = 2;       // always only after tapping the message

    /** Per type: property that allows 'Later' */
    private const SNOOZE_PROPERTIES = [
        'error' => 'SnoozeError',
        'warn'  => 'SnoozeWarning',
        'event' => 'SnoozeEvent',
        'task'  => 'SnoozeTask',
        'info'  => 'SnoozeInfo',
    ];

    /** Form fields that only apply with 'Later' switched on */
    private const SNOOZE_FIELDS = ['SnoozeError', 'SnoozeWarning', 'SnoozeEvent', 'SnoozeTask', 'SnoozeInfo', 'SnoozeButton', 'SnoozeTimes'];

    /** Names of the variables below the former script (it finds them by name, they have no ident) */
    private const LEGACY_DATA = 'Daten';
    private const LEGACY_NUMBER = 'Meldungsnummer';

    /** Name prefix of the events the former script created to remove expired messages */
    private const LEGACY_EVENT_PREFIX = 'Remove Message #';

    /** Major and minor version of the bridge (the build of the library is appended) */
    private const BRIDGE_VERSION = '9.1';

    /** Per type: maximum age property, counter variable, caption, color, icon (rank order) */
    private const TYPE_INFO = [
        'error' => ['MaxAgeError', 'CountError', 'Error', 0xF35A2C, 'circle-exclamation'],
        'warn'  => ['MaxAgeWarning', 'CountWarning', 'Warning', 0xFFC107, 'triangle-exclamation'],
        'event' => ['MaxAgeEvent', 'CountEvent', 'Event', 0xFF9800, 'bolt'],
        'task'  => ['MaxAgeTask', 'CountTask', 'Task', 0x11A0F3, 'list-check'],
        'info'  => ['MaxAgeInfo', 'CountInfo', 'Info', 0x58A906, 'circle-info'],
    ];

    /** Plural captions of the counter variables */
    private const COUNTER_NAMES = [
        'error' => 'Errors',
        'warn'  => 'Warnings',
        'event' => 'Events',
        'task'  => 'Tasks',
        'info'  => 'Infos',
    ];

    /** Presentation of the message count */
    private const PRESENTATION_COUNT = [
        'ICON'         => 'messages',
        'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
    ];

    // -------------------------------------------------------------------------
    // Methods
    // -------------------------------------------------------------------------

    /**
     * In contrast to Construct, this function is called only once when creating the instance and starting Symcon.
     * Therefore, status variables and module properties which the module requires permanently should be created here.
     *
     * @return void
     */
    public function Create(): void
    {
        //Never delete this line!
        parent::Create();

        // Messages
        $this->RegisterPropertyBoolean('SortByPriority', true);
        $this->RegisterPropertyBoolean('NewestFirst', true);
        $this->RegisterPropertyInteger('MaxAgeError', 0);
        $this->RegisterPropertyInteger('MaxAgeWarning', 0);
        $this->RegisterPropertyInteger('MaxAgeEvent', 3);
        $this->RegisterPropertyInteger('MaxAgeTask', 0);
        $this->RegisterPropertyInteger('MaxAgeInfo', 7);
        $this->RegisterPropertyInteger('MaxMessages', 200);
        // Notification
        $this->RegisterPropertyInteger('InstanceVisualization', 0);
        $this->RegisterPropertyString('NotificationSound', 'buzzer');
        $this->RegisterPropertyBoolean('RemoveNotification', true);
        // Tile
        $this->RegisterPropertyInteger('InstanceToolkit', 0);
        $this->RegisterPropertyBoolean('ShowIcons', true);
        $this->RegisterPropertyBoolean('ShowFilter', true);
        $this->RegisterPropertyInteger('MarkNew', self::MARK_NEW_CONFIRM);
        $this->RegisterPropertyBoolean('ShowSnooze', true);
        foreach (self::SNOOZE_PROPERTIES as $type => $property) {
            $this->RegisterPropertyBoolean($property, in_array($type, MessageList::SNOOZE_TYPES, true));
        }
        $this->RegisterPropertyInteger('SnoozeButton', self::SNOOZE_BUTTON_AUTO);
        $this->RegisterPropertyString('SnoozeTimes', $this->DefaultSnoozeTimes());
        // Advanced settings
        $this->RegisterPropertyBoolean('CreateCounters', false);
        $this->RegisterPropertyBoolean('UndoConfirm', false);
        $this->RegisterPropertyInteger('UndoTime', self::UNDO_TIME_MAX);

        // Persistent data (a buffer would be lost on restart)
        $this->RegisterAttributeString('Messages', '{}');
        $this->RegisterAttributeInteger('LastNumber', 0);

        // One timer for expiry, maximum age and end of snooze
        $this->RegisterTimer('CleanupTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Cleanup\', 0);');

        // Own HTML tile, also usable in fullscreen (Symcon 9.1)
        $this->SetVisualizationType(INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN);
    }

    /**
     * This function is called when deleting the instance during operation and when updating via "Module Control".
     * The function is not called when exiting Symcon.
     *
     * @return void
     */
    public function Destroy(): void
    {
        //Never delete this line!
        parent::Destroy();
    }

    /**
     * The content can be overwritten in order to transfer a self-created configuration page.
     * This way, content can be generated dynamically.
     * In this case, the "form.json" on the file system is completely ignored.
     *
     * @return string Content of the configuration page.
     */
    public function GetConfigurationForm(): string
    {
        // Get Form
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        // Extract Version
        $library = $this->Library();
        $version = sprintf('v%s.%d', $library['Version'], $library['Build']);
        $this->ModifyFormElement($form['actions'], 'Version', function (array &$element) use ($version): void
        {
            $element['caption'] = $version;
        });

        // Settings of 'Later' only with 'Later' switched on
        $snooze = $this->ReadPropertyBoolean('ShowSnooze');
        foreach (self::SNOOZE_FIELDS as $field) {
            $this->ModifyFormElement($form['elements'], $field, function (array &$element) use ($snooze): void
            {
                $element['enabled'] = $snooze;
            });
        }

        // Undo time only with undo switched on
        $undo = $this->ReadPropertyBoolean('UndoConfirm');
        $this->ModifyFormElement($form['elements'], 'UndoTime', function (array &$element) use ($undo): void
        {
            $element['enabled'] = $undo;
        });

        return (string) json_encode($form);
    }

    /**
     * Is executed when "Apply" is pressed on the configuration page and immediately after the instance has been created.
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();

        // Delete all registrations in order to readd them
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        // Status variables (only below the own instance)
        $this->MaintainVariable('Count', $this->Translate('Number of messages'), VARIABLETYPE_INTEGER, self::PRESENTATION_COUNT, 1, true);
        $this->MaintainVariable('Status', $this->Translate('Most important type'), VARIABLETYPE_INTEGER, $this->StatusPresentation(), 2, true);
        $counters = $this->ReadPropertyBoolean('CreateCounters');
        $position = 10;
        foreach (self::TYPE_INFO as $type => [, $ident, , , $icon]) {
            $presentation = ['ICON' => $icon, 'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION];
            $this->MaintainVariable($ident, $this->Translate(self::COUNTER_NAMES[$type]), VARIABLETYPE_INTEGER, $presentation, $position++, $counters);
        }

        // Other instances are not accessible before the kernel has started -> wait for it
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }

        // References and the colors of the Visu Toolkit (optional, read again after it changed)
        foreach ($this->GetReferenceList() as $reference) {
            $this->UnregisterReference($reference);
        }
        $visu = $this->ReadPropertyInteger('InstanceVisualization');
        if ($this->IsInstance($visu)) {
            $this->RegisterReference($visu);
        }
        $toolkit = $this->ReadPropertyInteger('InstanceToolkit');
        if ($this->IsInstance($toolkit)) {
            $this->RegisterReference($toolkit);
            foreach (self::TOOLKIT_MESSAGES as $message) {
                $this->RegisterMessage($toolkit, $message);
            }
        }

        // Clean up right away (also after a restart), which also sets variables, timer and tile
        $this->Cleanup();

        // Set status
        $this->SetStatus($this->IsInstance($visu) && !$this->IsTileVisu($visu) ? self::STATUS_NO_TILE_VISU : IS_ACTIVE);
    }

    /**
     * The content of the function can be overwritten in order to carry out own reactions to certain messages.
     * The function is only called for registered MessageIDs/SenderIDs combinations.
     *
     * data[0] = new value
     * data[1] = value changed?
     * data[2] = old value
     * data[3] = timestamp.
     *
     * @param int                                $timestamp Continuous counter timestamp
     * @param int                                $sender    Sender ID
     * @param int                                $message   ID of the message
     * @param array{0:mixed,1:bool,2:mixed,3:int} $data      Data of the message
     *
     * @return void
     */
    public function MessageSink(int $timestamp, int $sender, int $message, array $data): void
    {
        switch ($message) {
            case IPS_KERNELSTARTED:
                $this->LogDebug(__FUNCTION__, 'Kernel started -> apply changes!');
                $this->ApplyChanges();
                break;
            case IM_CHANGESETTINGS:
            case IM_CHANGESTATUS:
            case OM_UNREGISTER:
                if ($sender === $this->ReadPropertyInteger('InstanceToolkit')) {
                    $this->LogDebug(__FUNCTION__, 'Visu Toolkit changed -> update tile');
                    $this->UpdateVisualizationValue($this->GetFullUpdateMessage());
                }
                break;
        }
    }

    /**
     * Is called by the timer, the configuration form and the tile.
     *
     * @param string $ident Ident of the action
     * @param mixed  $value The value to be set
     *
     * @return void
     */
    public function RequestAction(string $ident, mixed $value): void
    {
        $this->LogDebug(__FUNCTION__, $ident . ' => ' . $this->Stringify($value));
        switch ($ident) {
            case 'Cleanup':
                $this->Cleanup();
                break;
            case 'Confirm':
                $this->Confirm((int) $value);
                break;
            case 'Snooze':
                $this->Snooze((string) $value);
                break;
            case 'Wake':
                $this->ChangeMessage(fn (array $messages): ?array => MessageList::Wake($messages, (int) $value));
                break;
            case 'TestMessage':
                $this->SendTestMessage((string) $value);
                break;
            case 'Refresh':
                $this->UpdateVisualizationValue($this->GetFullUpdateMessage());
                break;
            case 'ShowSnoozeCheck':
                foreach (self::SNOOZE_FIELDS as $field) {
                    $this->UpdateFormField($field, 'enabled', (bool) $value);
                }
                break;
            case 'UndoConfirmCheck':
                $this->UpdateFormField('UndoTime', 'enabled', (bool) $value);
                break;
            case 'RemoveAll':
                $count = $this->RemoveMessages('{"all":true}');
                $this->EchoMessage(sprintf($this->Translate('%d message(s) removed.'), $count));
                break;
            case 'LegacySelect':
                $this->UpdateFormField('LegacyTakeOver', 'caption', $this->Translate('Take over'));
                $this->UpdateFormField('LegacyTakeOver', 'enabled', false);
                $this->UpdateFormField('LegacyTest', 'enabled', false);
                break;
            case 'LegacyCheck':
                $this->ShowLegacyCheck($this->CheckLegacyScript((int) $value));
                break;
            case 'LegacyTakeOver':
                $this->TakeOverLegacyScript((int) $value);
                break;
            case 'LegacyTest':
                $this->TestBridge((int) $value);
                break;
            default:
                $this->LogDebug(__FUNCTION__, 'Invalid ident: ' . $ident);
                break;
        }
    }

    /**
     * If the HTML-SDK is to be used, this function must be overwritten in order to return the HTML content.
     *
     * @return string Initial display of a representation via HTML SDK
     */
    public function GetVisualizationTile(): string
    {
        // Add a script to set the values when loading, analogous to changes at runtime
        // Although the return from GetFullUpdateMessage is already JSON-encoded, json_encode is still executed a second time
        // This adds quotation marks to the string and any quotation marks within it are escaped correctly
        $handling = '<script>handleMessage(' . json_encode($this->GetFullUpdateMessage()) . ');</script>';
        // Add static HTML from file
        $module = file_get_contents(__DIR__ . '/module.html');
        // Important: $handling at the end, as the handleMessage function is only defined in the HTML
        return $module . $handling;
    }

    /**
     * WWXMM_AddMessage($id, $text, $type, $options);
     * Adds a message or updates the message with the same key.
     *
     * @param string $text    Message text
     * @param string $type    Type: error, warn, event, task or info (numbers 0-4 are accepted)
     * @param string $options JSON object with key, expires, removable, image, open, push, source, count, notification (empty = defaults)
     *
     * @return int Message number, 0 on error
     */
    public function AddMessage(string $text, string $type, string $options): int
    {
        $text = trim($text);
        if ($text === '') {
            $this->LogDebug(__FUNCTION__, 'Empty text');
            return 0;
        }
        $name = MessageList::NormalizeType($type);
        if ($name === null) {
            $this->LogMessage('Unknown message type "' . $type . '", using info', KL_WARNING);
            $name = 'info';
        }
        [$parsed, $errors] = MessageList::ParseOptions($options, time());
        foreach ($errors as $error) {
            $this->LogMessage($error, KL_WARNING);
        }
        if ($parsed === null) {
            return 0;
        }
        if (!$this->IsObject($parsed['open'])) {
            $parsed['open'] = 0;
        }
        if (!$this->IsInstance($parsed['source'])) {
            $parsed['source'] = 0;
        }
        $parsed['visu'] = $this->ReadPropertyInteger('InstanceVisualization');
        $maxMessages = max(0, $this->ReadPropertyInteger('MaxMessages'));
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($text, $name, $parsed, $maxMessages): array
        {
            $add = MessageList::Add($messages, $lastNumber, $text, $name, $parsed, time(), $maxMessages);
            return [$add['messages'], $add['lastNumber'], $add];
        });
        if ($state === null) {
            return 0;
        }
        $result = $state['result'];
        if ($result['dropped'] !== []) {
            $this->LogDebug(__FUNCTION__, 'Limit reached, dropped: ' . implode(', ', $result['dropped']));
        }
        if ($result['number'] === 0) {
            $this->LogMessage('Message list is full, message not added: ' . $text, KL_WARNING);
        }
        $this->Publish($state['messages'], $result['push'] ? array_merge($state['woken'], [$result['number']]) : $state['woken']);
        return $result['number'];
    }

    /**
     * WWXMM_RemoveMessages($id, $filter);
     * Removes all messages matching the filter.
     *
     * @param string $filter JSON object with number, key, type, source, before or all (empty = nothing)
     *
     * @return int Number of removed messages
     */
    public function RemoveMessages(string $filter): int
    {
        $parsed = $this->ParseFilter($filter);
        if ($parsed === null) {
            return 0;
        }
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($parsed): array
        {
            $numbers = MessageList::Match($messages, $parsed, true);
            foreach ($numbers as $number) {
                unset($messages[$number]);
            }
            return [$messages, $lastNumber, count($numbers)];
        });
        if ($state === null) {
            return 0;
        }
        $this->LogDebug(__FUNCTION__, $filter . ' => ' . $state['result']);
        $this->Publish($state['messages'], $state['woken']);
        return $state['result'];
    }

    /**
     * WWXMM_CountMessages($id, $filter);
     * Counts the messages matching the filter (snoozed messages included).
     *
     * @param string $filter JSON object with number, key, type, source or before (empty = all)
     *
     * @return int Number of messages
     */
    public function CountMessages(string $filter): int
    {
        $parsed = $this->ParseFilter($filter);
        if ($parsed === null) {
            return 0;
        }
        return count(MessageList::Match($this->ReadMessages(), $parsed, false));
    }

    /**
     * WWXMM_ListMessages($id, $filter);
     * Returns the messages matching the filter (snoozed messages included).
     *
     * @param string $filter JSON object with number, key, type, source or before (empty = all)
     *
     * @return string JSON object number => message
     */
    public function ListMessages(string $filter): string
    {
        $parsed = $this->ParseFilter($filter);
        if ($parsed === null) {
            return '{}';
        }
        $messages = $this->ReadMessages();
        return MessageList::Encode(array_intersect_key($messages, array_flip(MessageList::Match($messages, $parsed, false))));
    }

    /**
     * Show message via popup.
     *
     * @param string $caption Echo message
     *
     * @return void
     */
    protected function EchoMessage(string $caption): void
    {
        $this->UpdateFormField('EchoMessage', 'caption', $caption);
        $this->UpdateFormField('EchoPopup', 'visible', true);
    }

    /**
     * Removes due messages, wakes up snoozed ones and publishes the result.
     *
     * @return void
     */
    private function Cleanup(): void
    {
        $state = $this->Modify(fn (array $messages, int $lastNumber): array => [$messages, $lastNumber, null]);
        if ($state !== null) {
            $this->Publish($state['messages'], $state['woken']);
        }
    }

    /**
     * Confirms a message from the tile (only removable ones). 'Undo' is up to the tile, it confirms afterwards.
     *
     * @param int $number Message number
     *
     * @return void
     */
    private function Confirm(int $number): void
    {
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($number): array
        {
            $removable = ($messages[$number]['removable'] ?? false) === true;
            if ($removable) {
                unset($messages[$number]);
            }
            return [$messages, $lastNumber, $removable];
        });
        if ($state === null) {
            return;
        }
        if ($state['result'] !== true) {
            $this->LogDebug(__FUNCTION__, 'Not confirmable: ' . $number);
        }
        $this->Publish($state['messages'], $state['woken']);
    }

    /**
     * Snoozes a message; the time is calculated here from the selected row of the snooze times.
     *
     * @param string $value JSON object with number and index
     *
     * @return void
     */
    private function Snooze(string $value): void
    {
        $data = json_decode($value, true);
        if (!$this->ReadPropertyBoolean('ShowSnooze') || !is_array($data) || !is_int($data['number'] ?? null) || !is_int($data['index'] ?? null)) {
            $this->LogDebug(__FUNCTION__, 'Invalid: ' . $value);
            return;
        }
        $time = MessageList::ParseSnoozeTimes($this->ReadPropertyString('SnoozeTimes'))[$data['index']] ?? null;
        $until = ($time !== null) && $time['active'] ? MessageList::SnoozeTime($time['when'], $time['minutes'], $time['hour'], $time['minute'], time()) : null;
        if ($until === null) {
            $this->LogDebug(__FUNCTION__, 'Snooze time not available: ' . $value);
            return;
        }
        $types = $this->SnoozeTypes();
        $this->ChangeMessage(fn (array $messages): ?array => MessageList::Snooze($messages, $data['number'], $until, time(), $types));
    }

    /**
     * Applies a change of single messages (null = not allowed, nothing changes) and publishes the result.
     *
     * @param callable $change fn(array $messages): ?array
     *
     * @return void
     */
    private function ChangeMessage(callable $change): void
    {
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($change): array
        {
            $changed = $change($messages);
            return [$changed ?? $messages, $lastNumber, $changed !== null];
        });
        if ($state === null) {
            return;
        }
        if ($state['result'] !== true) {
            $this->LogDebug(__FUNCTION__, 'Change not allowed');
        }
        // Publish anyway, so a tile which hid the row shows it again
        $this->Publish($state['messages'], $state['woken']);
    }

    /**
     * Sends a test message from the configuration form.
     *
     * @param string $value JSON object with type and push
     *
     * @return void
     */
    private function SendTestMessage(string $value): void
    {
        $data = json_decode($value, true);
        $type = MessageList::NormalizeType($data['type'] ?? '') ?? 'info';
        $options = ['key' => 'test-' . $type, 'removable' => true, 'push' => ($data['push'] ?? false) === true, 'image' => self::TYPE_INFO[$type][4]];
        $text = sprintf($this->Translate('This is a test message (%s).'), $this->Translate(self::TYPE_INFO[$type][2]));
        $number = $this->AddMessage($text, $type, (string) json_encode($options));
        $this->EchoMessage(($number > 0) ? sprintf($this->Translate('Test message #%d sent.'), $number) : $this->Translate('Test message could not be sent!'));
    }

    /**
     * Examines a script for the takeover (reads only).
     *
     * @param int $scriptID Script ID
     *
     * @return array{ok: bool, update: bool, test: bool, lines: string[], hooks: string[], dataID: int, numberID: int}
     *               ok: can be taken over, update: is an outdated bridge to this instance, test: is a bridge to this instance
     */
    private function CheckLegacyScript(int $scriptID): array
    {
        $result = ['ok' => false, 'update' => false, 'test' => false, 'lines' => [], 'hooks' => [], 'dataID' => 0, 'numberID' => 0];
        if (($scriptID <= 1) || !IPS_ScriptExists($scriptID)) {
            $result['lines'][] = $this->Translate('Please select a script.');
            return $result;
        }
        $detect = MessageList::DetectScript((string) IPS_GetScriptContent($scriptID));
        if ($detect['kind'] === 'bridge') {
            $result['test'] = ($detect['instance'] === $this->InstanceID);
            $result['lines'][] = $result['test']
                ? $this->Translate('The script already forwards to this instance.')
                : sprintf($this->Translate('The script already forwards to instance #%d, one script can only belong to one instance.'), $detect['instance']);
            // The build does not matter, the content only changes with the version of the bridge
            $current = implode('.', array_slice(explode('.', $detect['version']), 0, 2));
            $result['update'] = $result['test'] && version_compare($current, self::BRIDGE_VERSION, '<');
            if ($result['update']) {
                $result['lines'][] = sprintf($this->Translate('The bridge has version %s and can be updated to version %s.'), ($detect['version'] !== '') ? $current : '?', self::BRIDGE_VERSION);
            }
            return $result;
        }
        if ($detect['kind'] !== 'legacy') {
            $result['lines'][] = $this->Translate('The script is not recognized as the former message script.');
            return $result;
        }
        [$dataID, $numberID] = $this->LegacyVariables($scriptID);
        if (($dataID === 0) || ($numberID === 0)) {
            $result['lines'][] = $this->Translate('The variables "Daten" and "Meldungsnummer" were not found directly below the script.');
            return $result;
        }
        $legacy = json_decode(GetValueString($dataID), true);
        $legacy = is_array($legacy) ? $legacy : [];
        $now = time();
        $expired = count(array_filter($legacy, fn ($message): bool => is_array($message) && ((int) ($message['expires'] ?? 0) > 0) && ((int) $message['expires'] <= $now)));
        $numbers = array_merge([GetValueInteger($numberID), $this->ReadAttributeInteger('LastNumber')], array_map('intval', array_keys($legacy)));
        $result['lines'][] = sprintf($this->Translate('Former message script, version %s.'), ($detect['version'] !== '') ? $detect['version'] : '?');
        $result['lines'][] = sprintf($this->Translate('Messages found: %d'), count($legacy));
        if ($expired > 0) {
            $result['lines'][] = sprintf($this->Translate('Of these, %d have already expired and are not taken over.'), $expired);
        }
        $result['lines'][] = sprintf($this->Translate('New messages continue with number %d.'), max($numbers) + 1);
        $own = count($this->ReadMessages());
        if ($own > 0) {
            $result['lines'][] = sprintf($this->Translate('This instance already has %d message(s), they are kept.'), $own);
        }
        if (count($detect['hooks']) === 1) {
            $result['lines'][] = sprintf($this->Translate('WebHook of the script: /hook/%s'), $detect['hooks'][0]);
        } elseif ($detect['hooks'] === []) {
            $result['lines'][] = $this->Translate('No WebHook found in the script.');
        } else {
            $result['lines'][] = sprintf($this->Translate('Several WebHooks found in the script: %s'), '/hook/' . implode(', /hook/', $detect['hooks']));
        }
        $result['ok'] = true;
        $result['hooks'] = $detect['hooks'];
        $result['dataID'] = $dataID;
        $result['numberID'] = $numberID;
        return $result;
    }

    /**
     * Shows the result of the check in a popup and enables the matching buttons.
     *
     * @param array{ok: bool, update: bool, test: bool, lines: string[]} $check Result of CheckLegacyScript
     *
     * @return void
     */
    private function ShowLegacyCheck(array $check): void
    {
        $this->UpdateFormField('LegacyTakeOver', 'caption', $this->Translate($check['update'] ? 'Update' : 'Take over'));
        $this->UpdateFormField('LegacyTakeOver', 'enabled', $check['ok'] || $check['update']);
        $this->UpdateFormField('LegacyTest', 'enabled', $check['test']);
        $this->EchoMessage(implode("\n", $check['lines']));
    }

    /**
     * Takes over the messages of the former script and replaces its content by the bridge.
     *
     * @param int $scriptID Script ID
     *
     * @return void
     */
    private function TakeOverLegacyScript(int $scriptID): void
    {
        $check = $this->CheckLegacyScript($scriptID);
        if ($check['update']) {
            $this->UpdateBridge($scriptID);
            return;
        }
        if (!$check['ok']) {
            $check['lines'][] = $this->Translate('The script cannot be taken over.');
            $this->ShowLegacyCheck($check);
            return;
        }
        // The same semaphore as the former script, so no call of it writes in between
        $lock = $scriptID . 'DataUpdate';
        if (!IPS_SemaphoreEnter($lock, self::LOCK_TIMEOUT)) {
            $this->EchoMessage($this->Translate('The former script is busy, please try again.'));
            return;
        }
        $import = null;
        $replaced = false;
        $restored = true;
        try {
            $old = (string) IPS_GetScriptContent($scriptID);
            $bridge = MessageList::Bridge($this->InstanceID, $this->BridgeVersion());
            $replaced = (@IPS_SetScriptContent($scriptID, $bridge) === true) && (IPS_GetScriptContent($scriptID) === $bridge);
            if ($replaced) {
                $import = $this->ImportLegacyData($check['dataID'], $check['numberID']);
            } elseif (IPS_GetScriptContent($scriptID) !== $old) {
                $restored = (@IPS_SetScriptContent($scriptID, $old) === true) && (IPS_GetScriptContent($scriptID) === $old);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        if (!$replaced) {
            $this->LogMessage('Could not replace the content of script #' . $scriptID . ($restored ? '' : ', restoring it failed as well'), KL_ERROR);
            $this->EchoMessage($restored
                ? $this->Translate('The content of the script could not be replaced, it remains unchanged.')
                : $this->Translate('The content of the script could not be replaced and the former content could not be restored. Please restore the script from your backup.'));
            return;
        }
        // A call of the former code which was already waiting for the semaphore may have written afterwards
        $late = $this->ImportLegacyData($check['dataID'], $check['numberID']);
        if (($import === null) && ($late === null)) {
            $this->LogMessage('Script #' . $scriptID . ' replaced, but its messages could not be imported', KL_ERROR);
            $this->EchoMessage($this->Translate('The script was replaced, but its messages could not be imported. They are still in the variable "Daten".'));
            return;
        }
        $imported = count($import['imported'] ?? []) + count($late['imported'] ?? []);
        $next = $this->ReadAttributeInteger('LastNumber') + 1;
        $this->LogMessage(sprintf('Former script #%d taken over: %d message(s) imported, next number %d', $scriptID, $imported, $next), KL_NOTIFY);
        $summary = sprintf($this->Translate('Done: %d message(s) taken over, new messages continue with number %d. The script now forwards to this instance.'), $imported, $next);
        $this->UpdateFormField('LegacyTakeOver', 'enabled', false);
        $this->UpdateFormField('LegacyTest', 'enabled', true);
        $this->EchoMessage($summary . "\n\n" . $this->LegacyCleanup($scriptID, $check['hooks']));
    }

    /**
     * Replaces an outdated bridge to this instance by the current one (messages and numbers are not touched).
     *
     * @param int $scriptID Script ID
     *
     * @return void
     */
    private function UpdateBridge(int $scriptID): void
    {
        $old = (string) IPS_GetScriptContent($scriptID);
        $bridge = MessageList::Bridge($this->InstanceID, $this->BridgeVersion());
        if ((@IPS_SetScriptContent($scriptID, $bridge) !== true) || (IPS_GetScriptContent($scriptID) !== $bridge)) {
            $restored = (IPS_GetScriptContent($scriptID) === $old)
                || ((@IPS_SetScriptContent($scriptID, $old) === true) && (IPS_GetScriptContent($scriptID) === $old));
            $this->LogMessage('Could not update the bridge in script #' . $scriptID . ($restored ? '' : ', restoring it failed as well'), KL_ERROR);
            $this->EchoMessage($restored
                ? $this->Translate('The content of the script could not be replaced, it remains unchanged.')
                : $this->Translate('The content of the script could not be replaced and the former content could not be restored. Please restore the script from your backup.'));
            return;
        }
        $this->LogMessage('Bridge in script #' . $scriptID . ' updated to version ' . $this->BridgeVersion(), KL_NOTIFY);
        $this->UpdateFormField('LegacyTakeOver', 'enabled', false);
        $this->UpdateFormField('LegacyTest', 'enabled', true);
        $this->EchoMessage(sprintf($this->Translate('Done: the bridge now has version %s.'), self::BRIDGE_VERSION));
    }

    /**
     * Imports the messages of the former data variables.
     *
     * @param int $dataID   Variable "Daten"
     * @param int $numberID Variable "Meldungsnummer"
     *
     * @return array{imported: int[], skipped: int[]}|null Result of the import, null on semaphore timeout
     */
    private function ImportLegacyData(int $dataID, int $numberID): ?array
    {
        $legacy = json_decode(GetValueString($dataID), true);
        $legacyLast = GetValueInteger($numberID);
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($legacy, $legacyLast): array
        {
            $import = MessageList::Import($messages, $lastNumber, $legacy, $legacyLast, time());
            return [$import['messages'], $import['lastNumber'], ['imported' => $import['imported'], 'skipped' => $import['skipped']]];
        });
        if ($state === null) {
            return null;
        }
        $this->LogDebug(__FUNCTION__, 'Imported: ' . implode(', ', $state['result']['imported']));
        $this->Publish($state['messages'], $state['woken']);
        return $state['result'];
    }

    /**
     * Finds the data variables directly below the former script (by name and type, it has no idents).
     *
     * @param int $scriptID Script ID
     *
     * @return array{0: int, 1: int} IDs of "Daten" and "Meldungsnummer", 0 if missing
     */
    private function LegacyVariables(int $scriptID): array
    {
        $dataID = 0;
        $numberID = 0;
        foreach (IPS_GetChildrenIDs($scriptID) as $child) {
            if (!IPS_VariableExists($child)) {
                continue;
            }
            $name = IPS_GetName($child);
            $type = IPS_GetVariable($child)['VariableType'];
            if (($name === self::LEGACY_DATA) && ($type === VARIABLETYPE_STRING)) {
                $dataID = $child;
            } elseif (($name === self::LEGACY_NUMBER) && ($type === VARIABLETYPE_INTEGER)) {
                $numberID = $child;
            }
        }
        return [$dataID, $numberID];
    }

    /**
     * Lists what the former script leaves behind (the module never touches it).
     *
     * @param int      $scriptID Script ID
     * @param string[] $hooks    WebHooks found in the former content
     *
     * @return string Text for the form
     */
    private function LegacyCleanup(int $scriptID, array $hooks): string
    {
        $variables = [];
        $events = 0;
        foreach (IPS_GetChildrenIDs($scriptID) as $child) {
            if (IPS_VariableExists($child)) {
                $variables[] = sprintf('%s (#%d)', IPS_GetName($child), $child);
            } elseif (IPS_EventExists($child) && str_starts_with(IPS_GetName($child), self::LEGACY_EVENT_PREFIX)) {
                $events++;
            }
        }
        $lines = [$this->Translate('No longer needed, remove it yourself after a test period:')];
        if ($variables !== []) {
            $lines[] = '• ' . sprintf($this->Translate('Variables below the script: %s'), implode(', ', $variables));
        }
        if ($events > 0) {
            $lines[] = '• ' . sprintf($this->Translate('%d event(s) "Remove Message #…" below the script'), $events);
        }
        foreach ($hooks as $hook) {
            $lines[] = '• ' . sprintf($this->Translate('WebHook /hook/%s in the WebHook Control'), $hook);
        }
        $lines[] = '• ' . $this->Translate('In the visualization: replace the link to "Meldungen" by this instance');
        return implode("\n", $lines);
    }

    /**
     * Adds a test message via the bridge and removes it again by its number.
     *
     * @param int $scriptID Script ID
     *
     * @return void
     */
    private function TestBridge(int $scriptID): void
    {
        if (!$this->CheckLegacyScript($scriptID)['test']) {
            $this->EchoMessage($this->Translate('The script is not a bridge to this instance.'));
            return;
        }
        $parameters = ['action' => 'add', 'text' => $this->Translate('Test message via the former script.'), 'type' => 'info', 'key' => 'test-bridge', 'removable' => true];
        $number = (int) IPS_RunScriptWaitEx($scriptID, $parameters);
        $removed = ($number > 0) ? (int) IPS_RunScriptWaitEx($scriptID, ['action' => 'remove', 'number' => $number]) : 0;
        if ($number === 0) {
            $this->EchoMessage($this->Translate('No message could be added via the script, please check the log.'));
        } elseif ($removed !== 1) {
            $this->EchoMessage(sprintf($this->Translate('Message #%d was added via the script, but could not be removed by its number.'), $number));
        } else {
            $this->EchoMessage(sprintf($this->Translate('The bridge works: message #%d was added and removed again via the script.'), $number));
        }
    }

    /**
     * Version of the bridge script.
     *
     * @return string e.g. 9.0.20261222
     */
    private function BridgeVersion(): string
    {
        return self::BRIDGE_VERSION . '.' . $this->Library()['Build'];
    }

    /**
     * Information about the library of this module.
     *
     * @return array<string, mixed> Result of IPS_GetLibrary
     */
    private function Library(): array
    {
        $instance = IPS_GetInstance($this->InstanceID);
        $module = IPS_GetModule($instance['ModuleInfo']['ModuleID']);
        return IPS_GetLibrary($module['LibraryID']);
    }

    /**
     * Updates status variables, timer and tile; sends the pushes. Called after leaving the semaphore.
     *
     * @param array<int, array<string, mixed>> $messages Current messages
     * @param int[]                            $pushes   Numbers of messages to push
     *
     * @return void
     */
    private function Publish(array $messages, array $pushes): void
    {
        $counts = MessageList::Counts($messages);
        $this->SetValueInteger('Count', array_sum($counts));
        $this->SetValueInteger('Status', MessageList::Status($messages));
        if ($this->ReadPropertyBoolean('CreateCounters')) {
            foreach (self::TYPE_INFO as $type => [, $ident]) {
                $this->SetValueInteger($ident, $counts[$type]);
            }
        }
        $this->SetTimerInterval('CleanupTimer', ($messages === []) ? 0 : MessageList::NextDue($messages, time(), $this->MaxAge()) * 1000);
        $this->UpdateVisualizationValue($this->GetFullUpdateMessage());
        $sent = [];
        foreach (array_unique($pushes) as $number) {
            if (isset($messages[$number]) && (($messages[$number]['push'] ?? false) === true)) {
                $notification = $this->Push($messages[$number]);
                if ($notification > 0) {
                    $sent[$number] = $notification;
                }
            }
        }
        if ($sent !== []) {
            $this->KeepNotifications($sent);
        }
    }

    /**
     * Keeps the IDs of the sent notifications at their messages, so they can be deleted together.
     *
     * @param array<int, int> $sent Message number => notification ID
     *
     * @return void
     */
    private function KeepNotifications(array $sent): void
    {
        $visu = $this->ReadPropertyInteger('InstanceVisualization');
        $state = $this->Modify(function (array $messages, int $lastNumber) use ($sent, $visu): array
        {
            $gone = [];
            foreach ($sent as $number => $notification) {
                if (isset($messages[$number])) {
                    $messages[$number]['notification'] = $notification;
                    $messages[$number]['visu'] = $visu;
                } else {
                    $gone[] = $notification;
                }
            }
            return [$messages, $lastNumber, $gone];
        });
        if ($state === null) {
            return;
        }
        // Message removed while its notification was being sent
        if ($this->RemovesNotifications()) {
            foreach ($state['result'] as $notification) {
                $this->DeleteNotification($visu, $notification);
            }
        }
        $this->Publish($state['messages'], $state['woken']);
    }

    /**
     * Checks if notifications are deleted together with their message.
     *
     * @return bool Switched on and supported by the system (the function is not documented)
     */
    private function RemovesNotifications(): bool
    {
        return $this->ReadPropertyBoolean('RemoveNotification') && function_exists('VISU_DeleteNotification');
    }

    /**
     * Deletes a notification in the visualization and on the devices.
     *
     * @param int $visu         Instance ID of the tile visualization
     * @param int $notification Notification ID
     *
     * @return void
     */
    private function DeleteNotification(int $visu, int $notification): void
    {
        if (!$this->IsTileVisu($visu)) {
            $this->LogDebug(__FUNCTION__, 'No tile visualization: ' . $visu);
            return;
        }
        // No log entry on failure: the user may have deleted the notification already
        // @phpstan-ignore function.notFound
        $deleted = @VISU_DeleteNotification($visu, $notification);
        $this->LogDebug(__FUNCTION__, $notification . ' => ' . ($deleted ? 'deleted' : 'not found'));
    }

    /**
     * Sends a message as push notification to the selected tile visualization.
     *
     * @param array<string, mixed> $message Message
     *
     * @return int Notification ID, 0 if not sent
     */
    private function Push(array $message): int
    {
        $visu = $this->ReadPropertyInteger('InstanceVisualization');
        if (!$this->IsTileVisu($visu)) {
            $this->LogDebug(__FUNCTION__, 'No tile visualization selected');
            return 0;
        }
        $type = (string) $message['type'];
        $title = $this->Translate(self::TYPE_INFO[$type][2] ?? 'Info') . ':';
        $icon = MessageList::IconName((string) $message['image']);
        $target = $this->IsObject((int) $message['open']) ? (int) $message['open'] : 0;
        // @phpstan-ignore function.notFound
        $notification = @VISU_PostNotificationEx($visu, $title, MessageList::PlainText((string) $message['text']), $icon, $this->ReadPropertyString('NotificationSound'), $target);
        if ($notification === false) {
            $this->LogMessage('Could not send push notification: ' . $message['text'], KL_WARNING);
        }
        return (int) $notification;
    }

    /**
     * Reads the messages without changing them (cleanup only applied to the result).
     *
     * @return array<int, array<string, mixed>> Messages
     */
    private function ReadMessages(): array
    {
        $messages = MessageList::Decode($this->ReadAttributeString('Messages'));
        return MessageList::Cleanup($messages, time(), $this->MaxAge(), fn (int $id): bool => IPS_InstanceExists($id))['messages'];
    }

    /**
     * Reads, cleans up, changes and writes the messages inside the semaphore of the instance.
     * Notifications of removed or snoozed messages are deleted afterwards (property RemoveNotification).
     *
     * @param callable $change fn(array $messages, int $lastNumber): array{0: array, 1: int, 2: mixed}
     *
     * @return array{result: mixed, messages: array<int, array<string, mixed>>, woken: int[]}|null Null on semaphore timeout
     */
    private function Modify(callable $change): ?array
    {
        $lock = 'WWXMM.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, self::LOCK_TIMEOUT)) {
            $this->LogMessage('Could not change messages: semaphore timeout', KL_ERROR);
            return null;
        }
        $notifications = [];
        try {
            $messages = MessageList::Decode($this->ReadAttributeString('Messages'));
            $before = $messages;
            $lastNumber = $this->ReadAttributeInteger('LastNumber');
            $cleanup = MessageList::Cleanup($messages, time(), $this->MaxAge(), fn (int $id): bool => IPS_InstanceExists($id));
            if ($cleanup['removed'] !== []) {
                $this->LogDebug(__FUNCTION__, 'Removed: ' . implode(', ', $cleanup['removed']));
            }
            [$messages, $newNumber, $result] = $change($cleanup['messages'], $lastNumber);
            if ($this->RemovesNotifications()) {
                ['messages' => $messages, 'notifications' => $notifications] = MessageList::DetachNotifications($before, $messages);
            }
            $this->WriteAttributeString('Messages', MessageList::Encode($messages));
            // The counter only ever grows, so stored numbers of callers never hit a foreign message
            $this->WriteAttributeInteger('LastNumber', max($lastNumber, $newNumber));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
        foreach ($notifications as $notification => $visu) {
            $this->DeleteNotification($visu, $notification);
        }
        return ['result' => $result, 'messages' => $messages, 'woken' => array_values(array_intersect($cleanup['woken'], array_keys($messages)))];
    }

    /**
     * Parses a filter and logs invalid ones.
     *
     * @param string $filter Filter as JSON
     *
     * @return array<string, mixed>|null Filter, null if invalid
     */
    private function ParseFilter(string $filter): ?array
    {
        [$parsed, $error] = MessageList::ParseFilter($filter);
        if ($parsed === null) {
            $this->LogMessage($error, KL_WARNING);
        }
        return $parsed;
    }

    /**
     * Maximum age in days per type from the properties.
     *
     * @return array<string, int> Type => days (0 = never)
     */
    private function MaxAge(): array
    {
        $result = [];
        foreach (self::TYPE_INFO as $type => [$property]) {
            $result[$type] = max(0, $this->ReadPropertyInteger($property));
        }
        return $result;
    }

    /**
     * Presentation of the status variable: fixed texts and colors per type.
     *
     * @return array<string, mixed> Presentation
     */
    private function StatusPresentation(): array
    {
        $intervals = [$this->Interval(-1, 'None', -1)];
        foreach (self::TYPE_INFO as $type => [, , $caption, $color]) {
            $intervals[] = $this->Interval(MessageList::TypeNumber($type), $caption, $color);
        }
        usort($intervals, fn (array $a, array $b): int => $a['IntervalMinValue'] <=> $b['IntervalMinValue']);
        $presentation = [
            'ICON'             => 'bell',
            'INTERVALS'        => (string) json_encode($intervals),
            'INTERVALS_ACTIVE' => true,
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
        ];
        return $this->TranslatePresentation($presentation, 'INTERVALS', 'ConstantValue');
    }

    /**
     * One interval of a value presentation with a fixed text (keys sorted).
     *
     * @param int    $value   Value
     * @param string $caption Fixed text (translated later)
     * @param int    $color   Color, -1 for none
     *
     * @return array<string, mixed> Interval
     */
    private function Interval(int $value, string $caption, int $color): array
    {
        return [
            'ColorActive'        => $color >= 0,
            'ColorValue'         => $color,
            'ConstantActive'     => true,
            'ConstantValue'      => $caption,
            'ContentColorActive' => false,
            'ContentColorValue'  => -1,
            'ConversionFactor'   => 1,
            'DigitsActive'       => false,
            'DigitsValue'        => 0,
            'IconActive'         => false,
            'IconValue'          => '',
            'IntervalMaxValue'   => $value,
            'IntervalMinValue'   => $value,
            'PrefixActive'       => false,
            'PrefixValue'        => '',
            'SuffixActive'       => false,
            'SuffixValue'        => '',
        ];
    }

    /**
     * Default snooze times (captions in the language of the system).
     *
     * @return string JSON of the list property
     */
    private function DefaultSnoozeTimes(): string
    {
        $time = fn (int $hour): string => (string) json_encode(['hour' => $hour, 'minute' => 0, 'second' => 0]);
        return (string) json_encode([
            ['Active' => true, 'Caption' => $this->Translate('1 hr.'), 'When' => MessageList::SNOOZE_MINUTES, 'Minutes' => 60, 'Time' => $time(9)],
            ['Active' => true, 'Caption' => $this->Translate('This evening'), 'When' => MessageList::SNOOZE_TODAY, 'Minutes' => 60, 'Time' => $time(18)],
            ['Active' => true, 'Caption' => $this->Translate('Tomorrow morning'), 'When' => MessageList::SNOOZE_TOMORROW, 'Minutes' => 60, 'Time' => $time(7)],
            ['Active' => true, 'Caption' => $this->Translate('Saturday'), 'When' => MessageList::SNOOZE_WEEKDAY + 6, 'Minutes' => 60, 'Time' => $time(9)],
        ]);
    }

    /**
     * Checks if the ID is an existing object (object selections are 1 when cleared).
     *
     * @param int $id Object ID
     *
     * @return bool True if the object exists
     */
    private function IsObject(int $id): bool
    {
        return ($id > 1) && IPS_ObjectExists($id);
    }

    /**
     * Checks if the ID is an existing instance.
     *
     * @param int $id Instance ID
     *
     * @return bool True if the instance exists
     */
    private function IsInstance(int $id): bool
    {
        return ($id > 1) && IPS_InstanceExists($id);
    }

    /**
     * Types of messages that can be snoozed ('Later').
     *
     * @return string[] Types in rank order
     */
    private function SnoozeTypes(): array
    {
        $types = [];
        foreach (self::SNOOZE_PROPERTIES as $type => $property) {
            if ($this->ReadPropertyBoolean($property)) {
                $types[] = $type;
            }
        }
        return $types;
    }

    /**
     * Checks if the ID is a tile visualization.
     *
     * @param int $id Instance ID
     *
     * @return bool True for a tile visualization
     */
    private function IsTileVisu(int $id): bool
    {
        return $this->IsInstance($id) && (IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::TILE_VISU_MODULE);
    }

    /**
     * Generate a message that updates all elements in the HTML display.
     *
     * @return string JSON encoded message information
     */
    private function GetFullUpdateMessage(): string
    {
        $messages = $this->ReadMessages();
        $removes = $this->RemovesNotifications();
        $list = [];
        foreach (MessageList::Sort($messages, $this->ReadPropertyBoolean('SortByPriority'), $this->ReadPropertyBoolean('NewestFirst')) as $number) {
            $message = $messages[$number];
            $source = (int) ($message['source'] ?? 0);
            $source = $this->IsInstance($source) ? $source : 0;
            $open = (int) $message['open'];
            if (!$this->IsObject($open)) {
                // Without a target the icon opens the sending instance (if there is one)
                $open = $source;
            }
            $list[] = [
                'n'      => $number,
                'type'   => (string) $message['type'],
                'text'   => MessageList::PlainText((string) $message['text']),
                'image'  => MessageList::IconName((string) $message['image']),
                'ts'     => (int) $message['timestamp'],
                'first'  => (int) ($message['first'] ?? $message['timestamp']),
                'count'  => (int) ($message['count'] ?? 1),
                'exp'    => (int) $message['expires'],
                'open'   => $open,
                'src'    => ($source > 0) ? IPS_GetName($source) : '',
                'ok'     => ($message['removable'] ?? false) === true,
                'snooze' => (int) ($message['snooze'] ?? 0),
                'both'   => $removes && ((int) ($message['notification'] ?? 0) > 0),
            ];
        }
        $snooze = [];
        foreach (MessageList::ParseSnoozeTimes($this->ReadPropertyString('SnoozeTimes')) as $index => $time) {
            if ($time['active']) {
                $snooze[] = ['i' => $index, 'c' => $time['caption'], 'w' => $time['when'], 'm' => $time['minutes'], 'h' => $time['hour'], 'mi' => $time['minute']];
            }
        }
        $news = $this->ReadPropertyInteger('MarkNew');
        if (!in_array($news, [self::MARK_NEW_OFF, self::MARK_NEW_LEAVE], true)) {
            $news = self::MARK_NEW_CONFIRM;
        }
        $button = $this->ReadPropertyInteger('SnoozeButton');
        if (!in_array($button, [self::SNOOZE_BUTTON_ALWAYS, self::SNOOZE_BUTTON_TAP], true)) {
            $button = self::SNOOZE_BUTTON_AUTO;
        }
        return (string) json_encode([
            'id'       => $this->InstanceID,
            'settings' => [
                'icons'        => $this->ReadPropertyBoolean('ShowIcons'),
                'filter'       => $this->ReadPropertyBoolean('ShowFilter'),
                'news'         => $news,
                'snooze'       => $this->ReadPropertyBoolean('ShowSnooze'),
                'snoozeTypes'  => $this->SnoozeTypes(),
                'snoozeButton' => $button,
                'undo'         => $this->ReadPropertyBoolean('UndoConfirm') ? max(self::UNDO_TIME_MIN, min(self::UNDO_TIME_MAX, $this->ReadPropertyInteger('UndoTime'))) : 0,
            ],
            'colors'   => $this->ToolkitColors(),
            'snooze'   => $snooze,
            'messages' => $list,
        ]);
    }

    /**
     * Colors of the selected Visu Toolkit instance for the tile (optional).
     *
     * @return array{roles: array<string, string>, contrast: float}|null Role => #RRGGBB and contrast threshold, null = own default colors
     */
    private function ToolkitColors(): ?array
    {
        $id = $this->ReadPropertyInteger('InstanceToolkit');
        if (!$this->IsInstance($id) || (IPS_GetInstance($id)['InstanceStatus'] !== IS_ACTIVE) || !function_exists('WWXVT_GetColors')) {
            return null;
        }
        try {
            // @phpstan-ignore function.notFound
            $colors = json_decode((string) WWXVT_GetColors($id), true);
        } catch (\Throwable $exception) {
            $this->LogDebug(__FUNCTION__, 'Colors not available: ' . $exception->getMessage());
            return null;
        }
        if (!is_array($colors) || ((int) ($colors['version'] ?? 0) < 1) || !is_array($colors['roles'] ?? null)) {
            $this->LogDebug(__FUNCTION__, 'Unknown format of the colors');
            return null;
        }
        $roles = [];
        foreach (self::TOOLKIT_ROLES as $role) {
            $value = $colors['roles'][$role] ?? null;
            if (is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value)) {
                $roles[$role] = $value;
            }
        }
        $contrast = is_numeric($colors['contrast'] ?? null) ? (float) $colors['contrast'] : 0.72;
        return ['roles' => $roles, 'contrast' => max(0.5, min(0.9, $contrast))];
    }
}
