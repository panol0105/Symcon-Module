<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/KnxAuto.php';
require_once __DIR__ . '/../libs/ListPart.php';
require_once __DIR__ . '/../libs/TileFont.php';
require_once __DIR__ . '/../libs/TileCore.php';

/**
 * Bewegungsmelder: schaltet bei Bewegung eine Szene (Symcon-Szenensteuerung) oder Lampen (aus Lampen-Listen).
 * Was geschaltet wird, legst du in der Kachel je Zeitfenster fest. Nach einer Nachlaufzeit ohne Bewegung
 * wird ausgeschaltet, eine andere Szene aufgerufen oder nichts getan. Die Automatik lässt sich sperren.
 *
 * Grundsatz „Hand geht vor“: Ist das Licht bei Bewegung schon an, ändert der Melder nichts und schaltet
 * später auch nicht aus. Ausgeschaltet wird nur, was der Melder selbst eingeschaltet hat.
 */
class Bewegungsmelder extends IPSModule
{
    use KnxAuto;
    use ListPart;
    use TileFont;
    use TileCore;

    private const LAMP_LIST = '{4E8B2D17-6C3A-4A90-B5F1-92D7E0C4A622}';
    private const MAX_RULES = 8;

    protected function listRoles(): array
    {
        return [
            'motion' => ['GA_Motion', 'MotionID', 'Bewegung', false, 1, 1],     // DPT 1.001
            'lux'    => ['GA_Lux', 'LuxID', 'Helligkeit', false, 9, 4],          // DPT 9.004 Lux
            'lock'   => ['GA_Lock', '', 'Sperre', true, 1, 1],                  // DPT 1.001 Sperrobjekt des Melders
            'after'  => ['GA_After', '', 'Nachlaufzeit', true, 7, 5],           // DPT 7.005 Sekunden, Nachlaufzeit im Melder
            'limit'  => ['GA_Limit', '', 'Helligkeitsschwelle', true, 9, 4],    // DPT 9.004 Lux, Einschaltschwelle im Melder
            // DPT 1.001 Taster „Licht ein/aus“ des Raums. Nur mithören; als „schreibend“ geführt, damit die Adresse nie abgefragt wird
            'hand'   => ['GA_Hand', '', 'Handbedienung', true, 1, 1]
        ];
    }

    public function Create()
    {
        parent::Create();
        $this->tileRegister();
        $this->RegisterPropertyString('Items', '[]');
        $this->RegisterPropertyInteger('LampScope', 0);      // 0 = ein Raum, 1 = mehrere Räume, 2 = alle Lampen
        $this->RegisterPropertyInteger('Room', 0);           // Lampen-Liste des Raums (0 = aus derselben Kategorie)
        $this->RegisterPropertyString('Rooms', '[]');        // Lampen-Listen mehrerer Räume [{InstanceID}]
        $this->RegisterPropertyInteger('KnxGateway', 0);
        $this->RegisterPropertyInteger('LuxThreshold', 30);
        $this->RegisterPropertyBoolean('PulseOnly', false);
        $this->RegisterPropertyBoolean('HandLock', false);   // Schalten von Hand sperrt den Melder, „Aus“ gibt ihn frei
        $this->RegisterPropertyInteger('HandRelease', 30);   // Freigabe nach Minuten ohne Bewegung, 0 = nie
        $this->RegisterPropertyBoolean('HandBlind', false);  // Melder meldet während der Sperre keine Bewegung
        $this->RegisterPropertyString('HandLamps', '[]');    // nur diese Lampen beachten [{Key}], leer = alle des Raums
        $this->RegisterAttributeString('KnxHash', '');
        $this->RegisterAttributeString('Rules', json_encode(self::defaultRules()));
        $this->RegisterAttributeString('Active', '');        // was der Melder gerade eingeschaltet hat
        $this->RegisterAttributeInteger('LockUntil', 0);     // 0 = frei, -1 = dauerhaft gesperrt, sonst Zeitpunkt
        $this->RegisterAttributeInteger('LastMotion', 0);
        $this->RegisterAttributeString('LockBy', '');        // '' = in der Kachel gesperrt, 'hand' = durch Schalten von Hand
        $this->RegisterAttributeInteger('LockAt', 0);
        $this->RegisterAttributeInteger('Seen', 0);          // zuletzt bekannte Anwesenheit
        $this->RegisterAttributeString('HandMin', '');       // in der Kachel eingestellte Freigabezeit {v, p}
        $this->RegisterAttributeString('LuxMax', '');        // in der Kachel eingestellte Schwelle {v, p}; p = Wert der Instanz beim Einstellen
        $this->RegisterTimer('Clock', 0, 'IPS_RequestAction($_IPS["TARGET"], "check", 0);');
        $this->RegisterTimer('Off', 0, 'IPS_RequestAction($_IPS["TARGET"], "off", 0);');
        if (!IPS_VariableProfileExists('BWM.Lock')) {
            IPS_CreateVariableProfile('BWM.Lock', 0);
            IPS_SetVariableProfileIcon('BWM.Lock', 'Lock');
            IPS_SetVariableProfileAssociation('BWM.Lock', false, 'Automatik aktiv', '', 0x1A9A46);
            IPS_SetVariableProfileAssociation('BWM.Lock', true, 'Gesperrt', '', 0xE5534B);
        }
        $this->RegisterVariableBoolean('Motion', 'Bewegung', '~Motion', 1);
        $this->RegisterVariableBoolean('Locked', 'Sperre', 'BWM.Lock', 2);
        $this->EnableAction('Locked');
        $this->SetVisualizationType(1);
    }

    private static function defaultRules(): array
    {
        return [
            ['id' => 'r1', 'name' => 'Tag', 'from' => '06:00', 'to' => '22:00', 'act' => ['t' => 'none', 'scene' => '', 'lights' => [], 'level' => 100], 'dark' => false, 'after' => 5, 'off' => ['t' => 'none', 'scene' => '']],
            ['id' => 'r2', 'name' => 'Nacht', 'from' => '22:00', 'to' => '06:00', 'act' => ['t' => 'none', 'scene' => '', 'lights' => [], 'level' => 100], 'dark' => false, 'after' => 2, 'off' => ['t' => 'none', 'scene' => '']]
        ];
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetBuffer('Choices', '');
        $this->listApply();
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        if (!$this->listItems()) {
            $this->SetStatus(203);
        }
        $this->updateMotionVar();
        $this->SetValue('Locked', $this->isLocked());
        // nach einem Neustart: was der Melder eingeschaltet hat, geht nach der Nachlaufzeit wieder aus
        $a = $this->active();
        if ($a && !$this->isLocked() && !$this->motionNow() && (int)$this->GetBuffer('OffAt') === 0) {
            $this->startOffTimer($a['after']);
        }
        $this->push();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message == VM_UPDATE) {
            foreach ($this->listItems() as $it) {
                if ($this->listVid($it, 'hand') === $SenderID) {
                    $this->onHand((bool)$Data[0]);
                    return;
                }
            }
            foreach ($this->listItems() as $it) {
                if ($this->listVid($it, 'motion') === $SenderID) {
                    $this->onMotion((bool)$Data[0]);
                    return;
                }
            }
            $this->push();
        }
    }

    public function GetConfigurationForm()
    {
        $scope = $this->ReadPropertyInteger('LampScope');
        return $this->tileJson([
            'status'   => array_merge($this->listStatusCodes(), [['code' => 203, 'icon' => 'inactive', 'caption' => 'Bitte mindestens einen Bewegungsmelder eintragen']]),
            'elements' => [
                ['type' => 'ExpansionPanel', 'caption' => 'KNX-Gruppenadressen', 'items' => $this->knxGatewayElements()],
                ['type' => 'Select', 'name' => 'LampScope', 'caption' => 'Welche Lampen kann dieser Melder schalten?',
                 'onChange' => 'IPS_RequestAction($id, "scopeForm", $LampScope);', 'options' => [
                    ['caption' => 'Lampen eines Raums', 'value' => 0],
                    ['caption' => 'Lampen mehrerer Räume', 'value' => 1],
                    ['caption' => 'Alle Lampen', 'value' => 2]
                 ]],
                ['type' => 'SelectInstance', 'name' => 'Room', 'caption' => 'Raum (Lampen-Liste; leer = aus derselben Kategorie wie dieser Melder)',
                 'validModules' => [self::LAMP_LIST], 'width' => '420px', 'visible' => $scope === 0],
                ['type' => 'List', 'name' => 'Rooms', 'caption' => 'Räume (Lampen-Listen)', 'visible' => $scope === 1,
                 'add' => true, 'delete' => true, 'rowCount' => 4, 'columns' => [
                    ['caption' => 'Lampen-Liste', 'name' => 'InstanceID', 'width' => 'auto', 'add' => 0, 'edit' => ['type' => 'SelectInstance', 'validModules' => [self::LAMP_LIST]]]
                 ]],
                ['type' => 'Label', 'name' => 'RoomInfo', 'caption' => $this->roomInfo()],
                ['type' => 'List', 'name' => 'Items', 'caption' => 'Bewegungsmelder dieses Bereichs (Bewegung von einem genügt)',
                 'add' => true, 'delete' => true, 'changeOrder' => true, 'rowCount' => 5, 'columns' => [
                    ['caption' => 'Name', 'name' => 'Name', 'width' => '160px', 'add' => 'Melder', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'GA Bewegung (1.001)', 'name' => 'GA_Motion', 'width' => '150px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'oder Variable', 'name' => 'MotionID', 'width' => '170px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'GA Helligkeit (9.004, optional)', 'name' => 'GA_Lux', 'width' => '190px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'oder Variable', 'name' => 'LuxID', 'width' => '170px', 'add' => 0, 'edit' => ['type' => 'SelectVariable']],
                    ['caption' => 'GA Sperre am Melder (optional)', 'name' => 'GA_Lock', 'width' => '190px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Sperre: 0 = gesperrt', 'name' => 'LockInvert', 'width' => '150px', 'add' => false, 'edit' => ['type' => 'CheckBox']],
                    ['caption' => 'GA Nachlaufzeit am Melder (7.005, optional)', 'name' => 'GA_After', 'width' => '270px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'GA Taster Licht ein/aus (1.001, optional)', 'name' => 'GA_Hand', 'width' => '250px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'GA Schwelle am Melder (9.004, optional)', 'name' => 'GA_Limit', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']]
                 ]],
                ['type' => 'NumberSpinner', 'name' => 'LuxThreshold', 'caption' => '„Nur wenn es dunkel ist“ bedeutet: Helligkeit höchstens', 'suffix' => 'Lux', 'minimum' => 0, 'maximum' => 2000],
                ['type' => 'Label', 'caption' => $this->luxInfo()],
                ['type' => 'CheckBox', 'name' => 'PulseOnly', 'caption' => 'Melder sendet nur „Bewegung = 1“ (kein 0): Nachlaufzeit ab der letzten Meldung'],
                ['type' => 'ExpansionPanel', 'caption' => 'Schalten von Hand', 'items' => [
                    ['type' => 'CheckBox', 'name' => 'HandLock', 'caption' => 'Licht von Hand einschalten oder dimmen sperrt den Melder, „Licht aus“ gibt ihn wieder frei'],
                    ['type' => 'NumberSpinner', 'name' => 'HandRelease', 'caption' => 'Automatisch freigeben und Licht ausschalten, wenn keine Bewegung mehr war seit (0 = nie)', 'suffix' => 'Minuten', 'minimum' => 0, 'maximum' => 720],
                    ['type' => 'CheckBox', 'name' => 'HandBlind', 'caption' => 'Melder meldet während der Sperre keine Bewegung: Freigabezeit ab dem letzten Schalten zählen'],
                    ['type' => 'List', 'name' => 'HandLamps', 'caption' => 'Nur diese Lampen beachten (leer = alle Lampen des Raums)', 'add' => true, 'delete' => true, 'rowCount' => 3, 'columns' => [
                        ['caption' => 'Lampe', 'name' => 'Key', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'Select', 'options' => $this->lampOptions()]]
                    ]],
                    ['type' => 'Label', 'caption' => 'Beachtet werden die Lampen-Listen, die Szenen-Kachel, die Status-Zentrale und die eingetragene Taster-Adresse. Was der Melder selbst schaltet, zählt nicht.']
                ]],
                ['type' => 'Label', 'caption' => 'Was bei Bewegung geschaltet wird (Szenen oder Lampen, je Uhrzeit), stellst du direkt in der Kachel ein. Lampen kommen aus deinen Lampen-Listen, Szenen aus der Symcon-Szenensteuerung.']
            ],
            'actions'  => [
                ['type' => 'Button', 'caption' => 'Für 1 Stunde sperren', 'onClick' => 'BWM_Lock($id, 60);'],
                ['type' => 'Button', 'caption' => 'Freigeben', 'onClick' => 'BWM_Lock($id, 0);'],
                ['type' => 'Button', 'caption' => 'Status abfragen', 'onClick' => 'IPS_RequestAction($id, "query", 0);']
            ]
        ]);
    }

    public function GetVisualizationTile()
    {
        $this->SetBuffer('Choices', '');     // beim Öffnen der Kachel immer die aktuelle Auswahl
        $html = file_get_contents(__DIR__ . '/module.html');
        return $this->tileFontCss() . $html . '<script>handleMessage(' . json_encode($this->buildState()) . ');</script>';
    }

    /**
     * Idents: "Locked" (Statusvariable), "lock" (Minuten: 0 = frei, -1 = dauerhaft), "rules" (JSON), "settings" (JSON),
     *         "check", "off", "query"
     */
    public function RequestAction($Ident, $Value)
    {
        if ($this->tileAction((string)$Ident, $Value)) {
            return;
        }
        switch ($Ident) {
            case 'Locked':
                $this->Lock($Value ? -1 : 0);
                return;
            case 'lock':
                $this->Lock((int)$Value);
                return;
            case 'rules':
                $this->SetRules(is_string($Value) ? $Value : json_encode($Value));
                return;
            case 'settings':
                $this->SetDetector(is_string($Value) ? $Value : json_encode($Value));
                return;
            case 'check':
                $this->check();
                return;
            case 'off':
                $this->switchOff();
                return;
            case 'query':
                $this->listRequestStatus();
                return;
            case 'scopeForm':
                // Formular: nur die passenden Felder zeigen (gilt erst nach „Übernehmen“)
                $this->UpdateFormField('Room', 'visible', (int)$Value === 0);
                $this->UpdateFormField('Rooms', 'visible', (int)$Value === 1);
                $this->UpdateFormField('RoomInfo', 'caption', 'Nach „Übernehmen“ wird die Auswahl angezeigt.');
                return;
        }
        throw new Exception('Ungültiger Ident: ' . $Ident);
    }

    /**
     * Von Hand geschaltet (BWM_Manual), wird von Lampen-Liste, Szenen und Status-Zentrale aufgerufen.
     * Keys: JSON-Liste der Lampen, z. B. ["L12345_0"]; On: true = an oder gedimmt, false = aus
     */
    public function Manual(string $Keys, bool $On): void
    {
        if (!$this->ReadPropertyBoolean('HandLock')) {
            return;
        }
        $watched = $this->handKeys();
        $keys = array_values(array_intersect($watched, array_map('strval', json_decode($Keys, true) ?: [])));
        if (!$keys) {
            return;
        }
        // gerade ausgeschaltete Lampen merken: die Rückmeldung vom Bus kommt erst etwas später
        $off = array_filter(json_decode($this->GetBuffer('HandOff') ?: '[]', true) ?: [], fn($t) => time() - $t < 15);
        foreach ($keys as $k) {
            if ($On) {
                unset($off[$k]);
            } else {
                $off[$k] = time();
            }
        }
        $this->SetBuffer('HandOff', json_encode($off));
        if (!$On) {
            $states = $this->lightStates();
            $rest = array_filter($watched, fn($k) => !isset($off[$k]) && ($states[$k]['on'] ?? false) === true);
            if ($rest) {
                $On = true;     // nur ein Teil ist aus, der Rest leuchtet weiter: bleibt Handbetrieb
            }
        }
        $this->onHand($On);
    }

    private function onHand(bool $on): void
    {
        if (!$this->ReadPropertyBoolean('HandLock')) {
            return;
        }
        if ($on) {
            if ($this->isLocked() && $this->ReadAttributeString('LockBy') === '') {
                return;         // in der Kachel gewählte Sperre bleibt, wie sie ist
            }
            $this->WriteAttributeInteger('LockAt', time());
            if ($this->ReadAttributeInteger('LockUntil') !== -1) {
                $this->Lock(-1);
            }
            $this->WriteAttributeString('LockBy', 'hand');
            $this->push();
        } elseif ($this->isLocked()) {
            // „Aus“ gibt frei, mit kurzer Pause zum Verlassen des Raums (die Uhr prüft alle 20 s)
            $this->WriteAttributeString('LockBy', 'off');
            $this->WriteAttributeInteger('LockUntil', time() + 20);
            $this->push();
        }
    }

    // Lampen, deren Schalten von Hand zählt
    private function handKeys(): array
    {
        $all = array_keys($this->lightStates());
        $only = array_filter(array_map(fn($r) => (string)($r['Key'] ?? ''), json_decode($this->ReadPropertyString('HandLamps'), true) ?: []));
        return $only ? array_values(array_intersect($all, $only)) : $all;
    }

    private function lampOptions(): array
    {
        $out = [['caption' => 'Bitte wählen', 'value' => '']];
        foreach ($this->lightStates() as $k => $l) {
            $out[] = ['caption' => $l['room'] . ': ' . $l['name'], 'value' => $k];
        }
        return $out;
    }

    // Freigabezeit nach Handbedienung in Minuten: aus der Kachel, sonst aus der Instanz
    private function handMinutes(): int
    {
        return $this->tuned('HandMin', 'HandRelease');
    }

    // Handbetrieb beenden, wenn lange niemand da war; das von Hand eingeschaltete Licht geht dabei aus
    private function checkHand(): void
    {
        $blind = $this->ReadPropertyBoolean('HandBlind');
        if (!$blind && $this->motionNow() === true) {
            $this->WriteAttributeInteger('Seen', time());
            return;
        }
        $min = $this->handMinutes();
        if ($this->ReadAttributeString('LockBy') !== 'hand' || !$this->isLocked() || $min <= 0) {
            return;
        }
        $since = $this->ReadAttributeInteger('LockAt');
        if (!$blind) {
            $since = max($since, $this->ReadAttributeInteger('Seen'), $this->ReadAttributeInteger('LastMotion'));
        }
        if (time() - $since < $min * 60) {
            return;
        }
        $states = $this->lightStates();
        foreach ($this->handKeys() as $k) {
            if (($states[$k]['on'] ?? false) === true) {
                [$ll, $i] = $this->lightKey($k);
                IPS_RequestAction($ll, 'autoswitch_' . $i, false);
            }
        }
        $this->WriteAttributeString('Active', '');
        $this->Lock(0);
    }

    // Automatik sperren (BWM_Lock): Minuten, 0 = freigeben, -1 = dauerhaft
    public function Lock(int $Minutes): void
    {
        $this->WriteAttributeString('LockBy', '');
        if ($Minutes === 0) {
            $this->WriteAttributeInteger('LockUntil', 0);
            $this->sendLock(false);
            // was der Melder eingeschaltet hat, geht nach der Nachlaufzeit aus, wenn niemand mehr da ist
            $a = $this->active();
            if ($a && !$this->motionNow()) {
                $this->startOffTimer($a['after']);
            }
        } else {
            $this->WriteAttributeInteger('LockUntil', $Minutes < 0 ? -1 : time() + $Minutes * 60);
            $this->SetTimerInterval('Off', 0);
            $this->SetBuffer('OffAt', '0');
            $this->sendLock(true);
        }
        $this->SetValue('Locked', $this->isLocked());
        $this->push();
    }

    // Zeitfenster setzen (BWM_SetRules), JSON wie in der Kachel
    public function SetRules(string $Rules): void
    {
        $in = json_decode($Rules, true);
        if (!is_array($in)) {
            throw new Exception('Ungültige Zeitfenster');
        }
        $out = [];
        foreach (array_slice(array_values($in), 0, self::MAX_RULES) as $i => $r) {
            $out[] = $this->cleanRule((array)$r, $i);
        }
        $this->WriteAttributeString('Rules', json_encode($out));
        $this->push();
    }

    /**
     * Nachlaufzeit und Helligkeitsschwelle setzen (BWM_SetDetector), JSON:
     *   {"luxMax": 40, "handMin": 30, "items": [{"i": 0, "after": 180, "limit": 60}]}
     * luxMax gilt für „Nur wenn es dunkel ist“ in den Zeitfenstern. after (Sekunden) und limit (Lux) gehen
     * an den Melder Nr. i (Reihenfolge der Instanz, ab 0). Was fehlt, bleibt unverändert.
     */
    public function SetDetector(string $Settings): void
    {
        $in = json_decode($Settings, true);
        if (!is_array($in)) {
            throw new Exception('Ungültige Einstellungen');
        }
        if (isset($in['luxMax']) && is_numeric($in['luxMax'])) {
            $this->WriteAttributeString('LuxMax', json_encode(['v' => max(0, min(2000, (int)$in['luxMax'])), 'p' => $this->ReadPropertyInteger('LuxThreshold')]));
        }
        if (isset($in['handMin']) && is_numeric($in['handMin'])) {
            $this->WriteAttributeString('HandMin', json_encode(['v' => max(0, min(720, (int)$in['handMin'])), 'p' => $this->ReadPropertyInteger('HandRelease')]));
        }
        $items = $this->listItems();
        $range = ['after' => [10, 65000], 'limit' => [1, 2000]];
        foreach (is_array($in['items'] ?? null) ? $in['items'] : [] as $row) {
            $it = $items[(int)($row['i'] ?? -1)] ?? null;
            if ($it === null) {
                continue;
            }
            foreach ($range as $role => [$min, $max]) {
                $id = isset($row[$role]) && is_numeric($row[$role]) ? $this->listVid($it, $role) : 0;
                if ($id > 0) {
                    $this->listSend($id, max($min, min($max, (int)$row[$role])));
                }
            }
        }
        $this->push();
    }

    // Zustand als JSON (BWM_GetState)
    public function GetState(): string
    {
        return $this->buildState();
    }

    // ---------- Zeitfenster ----------

    // Zeitfenster, immer vollständig (auch gespeicherte Daten älterer Versionen)
    private function rules(): array
    {
        $raw = json_decode($this->ReadAttributeString('Rules'), true);
        $out = [];
        foreach (is_array($raw) ? array_values($raw) : [] as $i => $r) {
            if (is_array($r)) {
                $out[] = $this->cleanRule($r, $i);
            }
        }
        return $out;
    }

    private function cleanRule(array $r, int $i): array
    {
        $time = fn($t, $d) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$t) ? (string)$t : $d;
        $scene = fn($s) => preg_match('/^\d+_\d+$/', (string)$s) ? (string)$s : '';
        $act = (array)($r['act'] ?? []);
        $t = in_array($act['t'] ?? '', ['scene', 'lights', 'none'], true) ? $act['t'] : 'none';
        $lights = array_values(array_filter(array_map('strval', (array)($act['lights'] ?? [])), fn($k) => preg_match('/^L\d+_\d+$/', $k)));
        $off = (array)($r['off'] ?? []);
        $ot = in_array($off['t'] ?? '', ['off', 'scene', 'none'], true) ? $off['t'] : 'none';
        if ($ot === 'off' && $t !== 'lights') {
            $ot = 'none';          // „Ausschalten“ gibt es nur für ausgewählte Lampen
        }
        $id = preg_match('/^[a-z0-9]{1,12}$/', (string)($r['id'] ?? '')) ? (string)$r['id'] : 'r' . substr(md5($i . json_encode($r)), 0, 6);
        return [
            'id'    => $id,
            'name'  => mb_substr(trim((string)($r['name'] ?? '')) ?: 'Zeitfenster ' . ($i + 1), 0, 30),
            'from'  => $time($r['from'] ?? '', '00:00'),
            'to'    => $time($r['to'] ?? '', '00:00'),
            'act'   => ['t' => $t, 'scene' => $t === 'scene' ? $scene($act['scene'] ?? '') : '', 'lights' => $t === 'lights' ? array_slice(array_unique($lights), 0, 40) : [],
                        'level' => max(1, min(100, (int)($act['level'] ?? 100)))],
            'dark'  => (bool)($r['dark'] ?? false),
            'after' => max(1, min(120, (int)($r['after'] ?? 5))),
            'off'   => ['t' => $ot, 'scene' => $ot === 'scene' ? $scene($off['scene'] ?? '') : '']
        ];
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hm));
        return $h * 60 + $m;
    }

    private static function inWindow(array $r, int $now): bool
    {
        $f = self::minutes($r['from']);
        $t = self::minutes($r['to']);
        if ($f === $t) {
            return true;                         // ganztägig
        }
        return $f < $t ? ($now >= $f && $now < $t) : ($now >= $f || $now < $t);
    }

    // erstes passendes Zeitfenster (Reihenfolge in der Kachel = Vorrang)
    private function currentRule(): ?array
    {
        $now = (int)date('G') * 60 + (int)date('i');
        foreach ($this->rules() as $r) {
            if (self::inWindow($r, $now)) {
                return $r;
            }
        }
        return null;
    }

    // ---------- Ablauf ----------

    private function onMotion(bool $value): void
    {
        $this->updateMotionVar();
        if ($value) {
            $this->WriteAttributeInteger('LastMotion', time());
        }
        if ($this->isLocked()) {
            $this->push();
            return;
        }
        $a = $this->active();
        $pulse = $this->ReadPropertyBoolean('PulseOnly');
        if ($value) {
            if ($a) {
                // weiterhin Bewegung: Licht bleibt an
                $pulse ? $this->startOffTimer($a['after']) : $this->stopOffTimer();
            } else {
                $this->switchOn();
            }
        } elseif ($a && !$this->motionNow()) {
            $this->startOffTimer($a['after']);
        }
        $this->push();
    }

    private function switchOn(): void
    {
        $r = $this->currentRule();
        if ($r === null || $r['act']['t'] === 'none') {
            $this->SendDebug('Bewegung', 'kein Zeitfenster mit Aktion', 0);
            return;
        }
        if ($r['dark']) {
            $lux = $this->lux();
            if ($lux !== null && $lux > $this->luxMax()) {
                $this->SetBuffer('Skipped', json_encode(['t' => time(), 'why' => 'hell']));
                $this->SendDebug('Bewegung', 'zu hell (' . $lux . ' lx)', 0);
                return;
            }
        }
        if ($r['act']['t'] === 'scene') {
            [$inst, $n] = array_map('intval', explode('_', $r['act']['scene'] . '_0'));
            if (!$this->sceneExists($inst, $n)) {
                return;
            }
            if ($this->activeSceneName($inst) === $this->sceneName($inst, $n)) {
                $this->SetBuffer('Skipped', json_encode(['t' => time(), 'why' => 'schon']));
                return;     // Szene läuft schon (z. B. von Hand gewählt): nichts tun, nichts ausschalten
            }
            $this->callScene($inst, $n);
        } else {
            $states = $this->lightStates();
            $keys = array_values(array_filter($r['act']['lights'], fn($k) => isset($states[$k])));
            if (!$keys) {
                return;
            }
            $allOn = !array_filter($keys, fn($k) => $states[$k]['on'] !== true);
            if ($allOn) {
                $this->SetBuffer('Skipped', json_encode(['t' => time(), 'why' => 'schon']));
                return;     // Licht ist schon an: Hand geht vor
            }
            foreach ($keys as $k) {
                [$ll, $i] = $this->lightKey($k);
                if ($r['act']['level'] < 100 && $states[$k]['dimmable']) {
                    IPS_RequestAction($ll, 'autodim_' . $i, $r['act']['level']);
                } else {
                    IPS_RequestAction($ll, 'autoswitch_' . $i, true);
                }
            }
        }
        $this->SetBuffer('Skipped', '');
        // Stand merken, damit später genau das ausgeschaltet wird – auch wenn das Zeitfenster inzwischen geändert wurde
        $this->WriteAttributeString('Active', json_encode([
            'rule' => $r['id'], 'name' => $r['name'], 't' => $r['act']['t'], 'lights' => $r['act']['lights'],
            'scene' => $r['act']['scene'], 'after' => $r['after'], 'off' => $r['off'], 'since' => time()
        ]));
        if ($this->ReadPropertyBoolean('PulseOnly')) {
            $this->startOffTimer($r['after']);
        }
    }

    private function switchOff(): void
    {
        $this->stopOffTimer();
        $a = $this->active();
        if (!$a || $this->isLocked()) {
            return;
        }
        if (!$this->ReadPropertyBoolean('PulseOnly') && $this->motionNow()) {
            return;     // inzwischen wieder Bewegung
        }
        switch ($a['off']['t']) {
            case 'off':
                foreach ($a['lights'] as $k) {
                    [$ll, $i] = $this->lightKey($k);
                    if (IPS_InstanceExists($ll)) {
                        IPS_RequestAction($ll, 'autoswitch_' . $i, false);
                    }
                }
                break;
            case 'scene':
                [$inst, $n] = array_map('intval', explode('_', $a['off']['scene'] . '_0'));
                if ($this->sceneExists($inst, $n)) {
                    $this->callScene($inst, $n);
                }
                break;
        }
        $this->WriteAttributeString('Active', '');
        $this->push();
    }

    private function check(): void
    {
        $until = $this->ReadAttributeInteger('LockUntil');
        if ($until > 0 && time() >= $until) {
            $this->Lock(0);
        }
        $this->checkHand();
        $this->listRefreshMissing();
        $this->push();
    }

    private function startOffTimer(int $minutes): void
    {
        $this->SetBuffer('OffAt', (string)(time() + $minutes * 60));
        $this->SetTimerInterval('Off', $minutes * 60 * 1000);
    }

    private function stopOffTimer(): void
    {
        $this->SetBuffer('OffAt', '0');
        $this->SetTimerInterval('Off', 0);
    }

    private function active(): ?array
    {
        $a = json_decode($this->ReadAttributeString('Active'), true);
        return is_array($a) ? $a : null;
    }

    private function isLocked(): bool
    {
        $u = $this->ReadAttributeInteger('LockUntil');
        return $u === -1 || $u > time();
    }

    private function sendLock(bool $locked): void
    {
        foreach ($this->listItems() as $it) {
            $id = $this->listVid($it, 'lock');
            if ($id > 0) {
                $this->listSend($id, empty($it['LockInvert']) ? $locked : !$locked);
            }
        }
    }

    // ---------- Melder ----------

    // true/false; null = kein Melder oder noch keine Meldung
    private function motionNow(): ?bool
    {
        $seen = false;
        foreach ($this->listItems() as $it) {
            $v = $this->listRead($it, 'motion');
            if ($v === null) {
                continue;
            }
            $seen = true;
            if ($v) {
                return true;
            }
        }
        return $seen ? false : null;
    }

    private function updateMotionVar(): void
    {
        $m = (bool)$this->motionNow();
        if ($this->GetValue('Motion') !== $m) {
            $this->SetValue('Motion', $m);
        }
    }

    // Schwelle für „Nur wenn es dunkel ist“: aus der Kachel, sonst aus der Instanz.
    // Wird der Wert danach in der Instanz geändert, gilt wieder die Instanz.
    private function luxMax(): int
    {
        return $this->tuned('LuxMax', 'LuxThreshold');
    }

    private function tuned(string $attribute, string $property): int
    {
        $p = $this->ReadPropertyInteger($property);
        $a = json_decode($this->ReadAttributeString($attribute) ?: 'null', true);
        return is_array($a) && isset($a['v'], $a['p']) && (int)$a['p'] === $p ? (int)$a['v'] : $p;
    }

    private function luxInfo(): string
    {
        return $this->luxMax() !== $this->ReadPropertyInteger('LuxThreshold')
            ? 'In der Kachel sind zurzeit ' . $this->luxMax() . ' Lux eingestellt. Änderst du den Wert hier, gilt wieder dieser.'
            : 'Die Schwelle lässt sich auch in der Kachel einstellen.';
    }

    // Melder, deren Nachlaufzeit oder Schwelle über den Bus einstellbar ist (null = noch kein Wert bekannt)
    private function detectorSettings(): array
    {
        $out = [];
        foreach ($this->listItems() as $i => $it) {
            $row = ['i' => $i, 'name' => trim((string)($it['Name'] ?? '')) ?: 'Melder ' . ($i + 1)];
            foreach (['after', 'limit'] as $role) {
                if ($this->listVid($it, $role) > 0) {
                    $v = $this->listRead($it, $role);
                    $row[$role] = $v === null ? null : (int)round((float)$v);
                }
            }
            if (count($row) > 2) {
                $out[] = $row;
            }
        }
        return $out;
    }

    // dunkelster Wert aller Melder mit Helligkeit
    private function lux(): ?float
    {
        $out = null;
        foreach ($this->listItems() as $it) {
            $v = $this->listRead($it, 'lux');
            if ($v !== null) {
                $out = $out === null ? (float)$v : min($out, (float)$v);
            }
        }
        return $out;
    }

    // ---------- Szenen und Lampen ----------

    /**
     * Szenensteuerungen: Instanzen mit Szenen-Variablen „SceneN“.
     * Erkannt am Modulnamen (Szenensteuerung / Scene Control) oder – falls der anders lautet – am Profil SZS.SceneControl.
     */
    private function sceneControls(): array
    {
        $out = [];
        foreach (IPS_GetInstanceList() as $iid) {
            $mid = IPS_GetInstance($iid)['ModuleInfo']['ModuleID'] ?? '';
            $byName = (bool)preg_match('/szene|scene/i', (string)(@IPS_GetModule($mid)['ModuleName'] ?? ''));
            $scenes = [];
            foreach (IPS_GetChildrenIDs($iid) as $c) {
                $o = IPS_GetObject($c);
                if ($o['ObjectType'] != 2 || !preg_match('/^Scene(\d+)$/', (string)$o['ObjectIdent'], $m) || !empty($o['ObjectIsHidden'])) {
                    continue;
                }
                $v = IPS_GetVariable($c);
                if (!$byName && ($v['VariableCustomProfile'] ?: $v['VariableProfile']) !== 'SZS.SceneControl') {
                    continue;
                }
                $scenes[] = ['n' => (int)$m[1], 'name' => IPS_GetName($c)];
            }
            if ($scenes) {
                usort($scenes, fn($a, $b) => $a['n'] <=> $b['n']);
                $out[] = ['id' => $iid, 'title' => IPS_GetName($iid), 'scenes' => $scenes];
            }
        }
        return $out;
    }

    private function sceneExists(int $inst, int $n): bool
    {
        return $inst > 0 && IPS_InstanceExists($inst) && (int)@IPS_GetObjectIDByIdent('Scene' . $n, $inst) > 0;
    }

    private function sceneName(int $inst, int $n): string
    {
        $id = (int)@IPS_GetObjectIDByIdent('Scene' . $n, $inst);
        return $id ? IPS_GetName($id) : '';
    }

    private function activeSceneName(int $inst): ?string
    {
        $id = (int)@IPS_GetObjectIDByIdent('ActiveScene', $inst);
        return $id ? (string)GetValue($id) : null;
    }

    private function callScene(int $inst, int $n): void
    {
        if (function_exists('SZS_CallScene')) {
            SZS_CallScene($inst, $n);
        } else {
            RequestAction((int)IPS_GetObjectIDByIdent('Scene' . $n, $inst), 2);
        }
    }

    private function lightKey(string $k): array
    {
        preg_match('/^L(\d+)_(\d+)$/', $k, $m);
        return [(int)($m[1] ?? 0), (int)($m[2] ?? 0)];
    }

    /**
     * Lampen-Listen, die dieser Melder schalten darf: [IDs, Art]
     * Art: „room“ (ein Raum, gewählt), „auto“ (ein Raum, aus derselben Kategorie), „rooms“ (mehrere Räume),
     *      „all“ (alle Lampen), „none“ (Raum gewünscht, aber nichts gefunden)
     */
    private function roomLists(): array
    {
        $all = IPS_GetInstanceListByModuleID(self::LAMP_LIST);
        $listed = [];
        foreach (json_decode($this->ReadPropertyString('Rooms'), true) ?: [] as $row) {
            $id = (int)($row['InstanceID'] ?? 0);
            if (in_array($id, $all, true) && !in_array($id, $listed, true)) {
                $listed[] = $id;
            }
        }
        switch ($this->ReadPropertyInteger('LampScope')) {
            case 2:
                return [$all, 'all'];
            case 1:
                return [$listed, 'rooms'];
        }
        $room = $this->ReadPropertyInteger('Room');
        if (in_array($room, $all, true)) {
            return [[$room], 'room'];
        }
        if ($listed) {
            return [$listed, 'rooms'];      // Übernahme aus Version 3.6 (dort gab es nur die Liste)
        }
        $parent = IPS_GetParent($this->InstanceID);
        $same = $parent > 0 ? array_values(array_filter($all, fn($ll) => IPS_GetParent($ll) === $parent)) : [];
        return $same ? [$same, 'auto'] : [[], 'none'];
    }

    private function roomInfo(): string
    {
        [$ids, $mode] = $this->roomLists();
        $names = implode(', ', array_map('IPS_GetName', $ids));
        switch ($mode) {
            case 'room':
            case 'rooms':
                return $ids ? 'Angeboten werden die Lampen aus: ' . $names : 'Bitte mindestens einen Raum (Lampen-Liste) hinzufügen.';
            case 'auto':
                return 'Kein Raum gewählt – automatisch aus derselben Kategorie: ' . $names;
            case 'all':
                return $ids ? 'Angeboten werden alle Lampen (' . $names . ').' : 'Noch keine Lampen-Liste angelegt.';
        }
        return 'Kein Raum gewählt und keine Lampen-Liste in derselben Kategorie – bitte einen Raum wählen.';
    }

    // Lampen der Lampen-Listen dieses Raums: Schlüssel => {name, room, on, dimmable}
    private function lightStates(): array
    {
        $out = [];
        if (!function_exists('LL_GetLights')) {
            return $out;
        }
        foreach ($this->roomLists()[0] as $ll) {
            foreach (json_decode((string)@LL_GetLights($ll), true) ?: [] as $l) {
                $out['L' . $ll . '_' . $l['i']] = ['name' => (string)$l['name'], 'room' => IPS_GetName($ll), 'on' => $l['on'],
                                                   'dimmable' => (bool)($l['dimmable'] ?? false), 'can' => (bool)($l['can'] ?? true)];
            }
        }
        return $out;
    }

    // ---------- Kachel ----------

    // Auswahl für die Kachel (Szenen, Lampen je Raum) – 30 s zwischengespeichert, weil Helligkeit und Bewegung oft melden
    private function choices(): array
    {
        $c = json_decode($this->GetBuffer('Choices') ?: 'null', true);
        if (is_array($c) && time() - $c['t'] < 30 && $c['scope'] === $this->ReadPropertyInteger('LampScope') . '|' . $this->ReadPropertyInteger('Room') . '|' . $this->ReadPropertyString('Rooms')) {
            return $c;
        }
        $rooms = [];
        foreach ($this->lightStates() as $k => $l) {
            if (!$l['can']) {
                continue;
            }
            $rooms[$l['room']] ??= ['name' => $l['room'], 'lights' => []];
            $rooms[$l['room']]['lights'][] = ['k' => $k, 'name' => $l['name'], 'dim' => $l['dimmable']];
        }
        $c = ['t' => time(), 'scope' => $this->ReadPropertyInteger('LampScope') . '|' . $this->ReadPropertyInteger('Room') . '|' . $this->ReadPropertyString('Rooms'),
              'rooms' => array_values($rooms), 'scenes' => $this->sceneControls(), 'mode' => $this->roomLists()[1]];
        $this->SetBuffer('Choices', json_encode($c));
        return $c;
    }

    private function buildState(): string
    {
        $ch = $this->choices();
        $cur = $this->currentRule();
        $a = $this->active();
        $skipped = json_decode($this->GetBuffer('Skipped') ?: 'null', true);
        return $this->tileJson([
            'motion'     => $this->motionNow(),
            'detectors'  => count($this->listItems()),
            'lastMotion' => $this->ReadAttributeInteger('LastMotion'),
            'locked'     => $this->isLocked(),
            'lockUntil'  => $this->ReadAttributeInteger('LockUntil'),
            'lockBy'     => $this->ReadAttributeString('LockBy'),
            'handMin'    => $this->ReadPropertyBoolean('HandLock') ? $this->handMinutes() : null,
            'active'     => $a ? ['rule' => $a['rule'], 'name' => $a['name'], 'offAt' => (int)$this->GetBuffer('OffAt') ?: null, 'off' => $a['off']['t'], 'after' => $a['after']] : null,
            'skipped'    => $skipped && time() - $skipped['t'] < 600 ? $skipped : null,
            'rules'      => $this->rules(),
            'current'    => $cur['id'] ?? null,
            'lux'        => $this->lux(),
            'luxMax'     => $this->luxMax(),
            'settings'   => $this->detectorSettings(),
            'pulseOnly'  => $this->ReadPropertyBoolean('PulseOnly'),
            'scenes'     => $ch['scenes'],
            'rooms'      => $ch['rooms'],
            'roomMode'   => $ch['mode'],
            'now'        => time(),
            'nowMin'     => (int)date('G') * 60 + (int)date('i'),
            'maxRules'   => self::MAX_RULES
        ]);
    }

}
