<?php

declare(strict_types=1);

class SolarHotWaterPumpControl extends IPSModule
{
    private const STATUS_ACTIVE = 102;
    private const STATUS_DISABLED = 104;
    private const STATUS_CONFIG_INCOMPLETE = 201;
    private const STATUS_VARIABLE_TYPE_INVALID = 202;
    private const STATUS_PUMP_ACTION_MISSING = 203;
    private const STATUS_RUNTIME_FAULT = 204;
    private const STATUS_PARAMETER_INVALID = 205;

    private const STATE_IDLE = 'IDLE';
    private const STATE_PROBE = 'PROBE';
    private const STATE_HEATING = 'HEATING';
    private const STATE_TANK_LOCKOUT = 'TANK_MAX_LOCKOUT';
    private const STATE_FAULT = 'FAULT';

    public function Create(): void
    {
        parent::Create();

        // General configuration
        $this->RegisterPropertyBoolean('Enabled', false);
        $this->RegisterPropertyBoolean('Debug', false);

        // Object tree variable selections
        $this->RegisterPropertyInteger('SolarTemperatureVariableID', 0);
        $this->RegisterPropertyInteger('TankTemperatureVariableID', 0);
        $this->RegisterPropertyInteger('PumpSwitchVariableID', 0);
        $this->RegisterPropertyBoolean('PumpOnValue', true);

        // Differential control
        $this->RegisterPropertyFloat('DeltaTOn', 8.0);
        $this->RegisterPropertyFloat('DeltaTOff', 4.0);

        // Tank safety
        $this->RegisterPropertyFloat('TankMaxStop', 65.0);
        $this->RegisterPropertyFloat('TankMaxResume', 62.0);
        $this->RegisterPropertyFloat('TankEmergencyMax', 70.0);

        // Probe behaviour
        $this->RegisterPropertyInteger('ProbeIntervalMinutes', 10);
        $this->RegisterPropertyInteger('ProbeRunSeconds', 60);
        $this->RegisterPropertyInteger('ProbeEvaluationWindowSeconds', 20);

        // Optional weather-station gate for automatic probes
        $this->RegisterPropertyBoolean('UseSolarRadiationGate', false);
        $this->RegisterPropertyInteger('SolarRadiationVariableID', 0);
        $this->RegisterPropertyFloat('RadiationProbeThreshold', 120.0);
        $this->RegisterPropertyFloat('RadiationMediumThreshold', 250.0);
        $this->RegisterPropertyFloat('RadiationHighThreshold', 500.0);
        $this->RegisterPropertyInteger('RadiationBelowThresholdRecheckMinutes', 15);
        $this->RegisterPropertyInteger('RadiationLowProbeIntervalMinutes', 30);
        $this->RegisterPropertyInteger('RadiationMediumProbeIntervalMinutes', 15);
        $this->RegisterPropertyInteger('RadiationHighProbeIntervalMinutes', 5);

        $this->RegisterPropertyBoolean('UseIlluminanceGate', false);
        $this->RegisterPropertyInteger('IlluminanceVariableID', 0);
        $this->RegisterPropertyFloat('IlluminanceProbeThreshold', 10000.0);

        // Anti-cycling and scheduler
        $this->RegisterPropertyInteger('MinHeatingRunSeconds', 180);
        $this->RegisterPropertyInteger('MinOffSeconds', 300);
        $this->RegisterPropertyInteger('ControlLoopSeconds', 5);

        // Runtime storage
        $this->RegisterAttributeString('RuntimeData', json_encode($this->GetDefaultRuntimeData()));

        // Status variables
        $this->RegisterVariableString('ControllerState', $this->Translate('Controller State'), '', 10);
        $this->DisableAction('ControllerState');

        $this->RegisterVariableString('LastDecision', $this->Translate('Last Decision'), '', 20);
        $this->DisableAction('LastDecision');

        $this->RegisterVariableBoolean('PumpRequested', $this->Translate('Pump Requested'), '~Switch', 30);
        $this->DisableAction('PumpRequested');

        $this->RegisterVariableFloat('ValidSolarTemperature', $this->Translate('Valid Solar Temperature'), '~Temperature', 40);
        $this->DisableAction('ValidSolarTemperature');

        $this->RegisterVariableFloat('TemperatureDifference', $this->Translate('Temperature Difference'), '', 50);
        $this->DisableAction('TemperatureDifference');

        $this->RegisterVariableString('ProbeGateStatus', $this->Translate('Probe Gate Status'), '', 60);
        $this->DisableAction('ProbeGateStatus');

        $this->RegisterVariableFloat('LastSolarRadiation', $this->Translate('Last Solar Radiation'), '', 70);
        $this->DisableAction('LastSolarRadiation');

        $this->RegisterVariableFloat('LastIlluminance', $this->Translate('Last Illuminance'), '', 80);
        $this->DisableAction('LastIlluminance');

        $this->RegisterTimer('ControlLoop', 0, 'SHWPC_Tick($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $runtime = $this->GetRuntimeData();
        $this->SetControllerStateVariable((string) ($runtime['state'] ?? self::STATE_IDLE));
        $this->SetPumpRequestedVariable((bool) ($runtime['pumpRequested'] ?? false));
        $this->SetProbeGateStatusVariable((string) ($runtime['lastProbeGateStatus'] ?? 'Probe gate not yet evaluated.'));

        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->SetTimerInterval('ControlLoop', 0);
            $this->ForcePumpOffIfPossible('Controller disabled in configuration');

            $runtime = $this->GetDefaultRuntimeData();
            $runtime['state'] = self::STATE_IDLE;
            $runtime['lastDecision'] = 'Controller disabled; pump forced off if possible.';
            $runtime['lastProbeGateStatus'] = 'Controller disabled; automatic probe gate inactive.';
            $runtime['nextProbeAt'] = 0;
            $this->WriteRuntimeData($runtime);
            $this->SetControllerStateVariable('DISABLED');
            $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
            $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
            $this->SetStatus(self::STATUS_DISABLED);
            $this->DebugLog('ApplyChanges completed: controller disabled.');
            return;
        }

        $validationStatus = $this->ValidateConfiguration();
        if ($validationStatus !== self::STATUS_ACTIVE) {
            $this->SetTimerInterval('ControlLoop', 0);
            $this->ForcePumpOffIfPossible('Configuration invalid; pump forced off where possible');
            $this->SetStatus($validationStatus);
            $this->SetLastDecisionVariable('Configuration invalid; control loop stopped.');
            $this->SetProbeGateStatusVariable('Configuration invalid; automatic probe gate unavailable.');
            $this->DebugLog('ApplyChanges stopped controller due to invalid configuration. Status=' . $validationStatus);
            return;
        }

        $loopSeconds = max(1, $this->ReadPropertyInteger('ControlLoopSeconds'));
        $this->SetTimerInterval('ControlLoop', $loopSeconds * 1000);

        if (($runtime['state'] ?? '') === self::STATE_FAULT) {
            $this->DebugLog('ApplyChanges kept runtime state FAULT. Tick will re-evaluate recovery.');
        }

        $this->SetStatus(self::STATUS_ACTIVE);
        $this->DebugLog('ApplyChanges completed: controller active, loop interval=' . $loopSeconds . 's.');
    }

    public function Tick(): void
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            return;
        }

        $validationStatus = $this->ValidateConfiguration();
        if ($validationStatus !== self::STATUS_ACTIVE) {
            $this->SetStatus($validationStatus);
            $this->ForcePumpOffIfPossible('Tick detected invalid configuration');
            $this->SetLastDecisionVariable('Tick aborted because configuration is invalid.');
            $this->DebugLog('Tick aborted. Invalid configuration status=' . $validationStatus);
            return;
        }

        $now = time();
        $runtime = $this->GetRuntimeData();

        $solar = $this->ReadTemperatureVariable($this->ReadPropertyInteger('SolarTemperatureVariableID'));
        $tank = $this->ReadTemperatureVariable($this->ReadPropertyInteger('TankTemperatureVariableID'));

        if ($solar === null || $tank === null) {
            $this->EnterFault($runtime, 'Temperature sensor value unavailable or non-numeric.');
            return;
        }

        $this->DebugLog(sprintf(
            'Tick state=%s solar=%.2f°C tank=%.2f°C.',
            (string) ($runtime['state'] ?? self::STATE_IDLE),
            $solar,
            $tank
        ));

        $emergencyMax = $this->ReadPropertyFloat('TankEmergencyMax');
        if ($tank >= $emergencyMax) {
            $this->EnterFault(
                $runtime,
                sprintf('Emergency tank temperature reached: %.2f°C >= %.2f°C.', $tank, $emergencyMax)
            );
            return;
        }

        if (($runtime['state'] ?? self::STATE_IDLE) === self::STATE_FAULT) {
            $this->RecoverFromFaultIfSafe($runtime, $tank);
            return;
        }

        $tankMaxStop = $this->ReadPropertyFloat('TankMaxStop');
        if ($tank >= $tankMaxStop && ($runtime['state'] ?? self::STATE_IDLE) !== self::STATE_TANK_LOCKOUT) {
            $this->EnterTankLockout($runtime, $tank);
            return;
        }

        switch ((string) ($runtime['state'] ?? self::STATE_IDLE)) {
            case self::STATE_PROBE:
                $this->HandleProbeState($runtime, $solar, $tank, $now);
                break;

            case self::STATE_HEATING:
                $this->HandleHeatingState($runtime, $solar, $tank, $now);
                break;

            case self::STATE_TANK_LOCKOUT:
                $this->HandleTankLockoutState($runtime, $tank, $now);
                break;

            case self::STATE_IDLE:
            default:
                $this->HandleIdleState($runtime, $now);
                break;
        }
    }

    public function RunProbeNow(): void
    {
        if (!$this->ReadPropertyBoolean('Enabled')) {
            $this->SetLastDecisionVariable('Cannot start probe: controller is disabled.');
            $this->DebugLog('RunProbeNow ignored because controller is disabled.');
            return;
        }

        $validationStatus = $this->ValidateConfiguration();
        if ($validationStatus !== self::STATUS_ACTIVE) {
            $this->SetStatus($validationStatus);
            $this->SetLastDecisionVariable('Cannot start probe: configuration is invalid.');
            $this->DebugLog('RunProbeNow ignored because configuration is invalid. Status=' . $validationStatus);
            return;
        }

        $runtime = $this->GetRuntimeData();

        if (($runtime['state'] ?? self::STATE_IDLE) === self::STATE_HEATING) {
            $this->SetLastDecisionVariable('Probe not started: solar heating is already active.');
            $this->DebugLog('RunProbeNow ignored because heating is already active.');
            return;
        }

        if (($runtime['state'] ?? self::STATE_IDLE) === self::STATE_TANK_LOCKOUT) {
            $this->SetLastDecisionVariable('Probe not started: tank maximum lockout is active.');
            $this->DebugLog('RunProbeNow ignored because tank lockout is active.');
            return;
        }

        $runtime['state'] = self::STATE_IDLE;
        $runtime['nextProbeAt'] = 0;
        $runtime['probeSamples'] = [];
        $runtime['manualProbeRequested'] = true;
        $runtime['lastDecision'] = 'Manual probe requested; weather gate will be bypassed once.';
        $runtime['lastProbeGateStatus'] = 'Manual probe pending: weather gate bypass requested.';
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
        $this->DebugLog('Manual probe requested; next Tick will start the probe immediately and bypass the weather gate once.');

        $this->Tick();
    }

    public function ResetController(): void
    {
        $this->ForcePumpOffIfPossible('Manual controller reset');

        $now = time();
        $runtime = $this->GetDefaultRuntimeData();
        $runtime['state'] = self::STATE_IDLE;
        $runtime['lastPumpChangeAt'] = $now;
        $runtime['lastPumpOffAt'] = $now;
        $runtime['nextProbeAt'] = $now + max(0, $this->ReadPropertyInteger('MinOffSeconds'));
        $runtime['lastDecision'] = 'Controller reset manually; pump switched off.';
        $runtime['lastProbeGateStatus'] = 'Controller reset; automatic probe gate will be evaluated at the next due probe.';
        $this->WriteRuntimeData($runtime);

        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
        $this->SetPumpRequestedVariable(false);
        $this->SetStatus($this->ReadPropertyBoolean('Enabled') ? self::STATUS_ACTIVE : self::STATUS_DISABLED);
        $this->DebugLog('Controller reset manually. Next probe at timestamp ' . $runtime['nextProbeAt'] . '.');
    }

    private function HandleIdleState(array $runtime, int $now): void
    {
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetPumpRequestedVariable(false);

        $nextProbeAt = (int) ($runtime['nextProbeAt'] ?? 0);
        $lastPumpOffAt = (int) ($runtime['lastPumpOffAt'] ?? 0);
        $minimumOffSeconds = max(0, $this->ReadPropertyInteger('MinOffSeconds'));

        if ($now < $nextProbeAt) {
            return;
        }

        if ($lastPumpOffAt > 0 && ($now - $lastPumpOffAt) < $minimumOffSeconds) {
            $runtime['nextProbeAt'] = $lastPumpOffAt + $minimumOffSeconds;
            $this->WriteRuntimeData($runtime);
            $this->DebugLog('Idle: probe delayed by minimum off-time until timestamp ' . $runtime['nextProbeAt'] . '.');
            return;
        }

        $manualProbeRequested = (bool) ($runtime['manualProbeRequested'] ?? false);
        if ($manualProbeRequested) {
            $gateDecision = [
                'allowed' => true,
                'intervalSeconds' => max(60, $this->ReadPropertyInteger('ProbeIntervalMinutes') * 60),
                'recheckSeconds' => 0,
                'status' => 'Manual probe started: weather gate bypassed once.',
                'radiation' => null,
                'illuminance' => null
            ];
        } else {
            $gateDecision = $this->EvaluateAutomaticProbeGate();
        }

        $this->ApplyProbeGateSnapshot($gateDecision);

        if (!(bool) ($gateDecision['allowed'] ?? false)) {
            $recheckSeconds = max(60, (int) ($gateDecision['recheckSeconds'] ?? 60));
            $runtime['nextProbeAt'] = $now + $recheckSeconds;
            $runtime['lastProbeGateStatus'] = (string) ($gateDecision['status'] ?? 'Automatic probe blocked by weather gate.');
            $runtime['lastDecision'] = $runtime['lastProbeGateStatus'];
            $this->WriteRuntimeData($runtime);
            $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
            $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
            $this->DebugLog('Idle: ' . $runtime['lastDecision']);
            return;
        }

        $runtime['state'] = self::STATE_PROBE;
        $runtime['stateSince'] = $now;
        $runtime['probeStartedAt'] = $now;
        $runtime['probeSamples'] = [];
        $runtime['manualProbeRequested'] = false;
        $runtime['lastProbeGateStatus'] = (string) ($gateDecision['status'] ?? 'Automatic probe gate open.');
        $runtime['lastDecision'] = $runtime['lastProbeGateStatus'] . ' Probe cycle started to refresh solar circuit temperature.';
        $runtime['pumpRequested'] = true;
        $runtime['lastPumpChangeAt'] = $now;

        $this->CommandPump(true, 'Starting probe cycle');
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_PROBE);
        $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(true);
        $this->DebugLog('State transition IDLE -> PROBE. ' . $runtime['lastDecision']);
    }

    private function HandleProbeState(array $runtime, float $solar, float $tank, int $now): void
    {
        $probeStartedAt = (int) ($runtime['probeStartedAt'] ?? $now);
        $probeRunSeconds = max(1, $this->ReadPropertyInteger('ProbeRunSeconds'));
        $elapsed = $now - $probeStartedAt;

        $samples = is_array($runtime['probeSamples'] ?? null) ? $runtime['probeSamples'] : [];
        $samples[] = ['ts' => $now, 'solar' => $solar];
        $runtime['probeSamples'] = $samples;

        $this->CommandPump(true, 'Probe state active');

        if ($elapsed < $probeRunSeconds) {
            $this->WriteRuntimeData($runtime);
            $this->DebugLog('Probe active: elapsed=' . $elapsed . 's of ' . $probeRunSeconds . 's.');
            return;
        }

        $evaluationWindowSeconds = min(
            $probeRunSeconds,
            max(1, $this->ReadPropertyInteger('ProbeEvaluationWindowSeconds'))
        );
        $evaluationStart = $probeStartedAt + $probeRunSeconds - $evaluationWindowSeconds;

        $finalWindowTemperatures = [];
        foreach ($samples as $sample) {
            if (!is_array($sample)) {
                continue;
            }

            $timestamp = (int) ($sample['ts'] ?? 0);
            $temperature = $sample['solar'] ?? null;
            if ($timestamp >= $evaluationStart && is_numeric($temperature)) {
                $finalWindowTemperatures[] = (float) $temperature;
            }
        }

        $validSolarTemperature = count($finalWindowTemperatures) > 0
            ? max($finalWindowTemperatures)
            : $solar;

        $delta = $validSolarTemperature - $tank;
        $this->SetValidSolarTemperatureVariable($validSolarTemperature);
        $this->SetTemperatureDifferenceVariable($delta);

        $deltaTOn = $this->ReadPropertyFloat('DeltaTOn');
        if ($delta >= $deltaTOn) {
            $runtime['state'] = self::STATE_HEATING;
            $runtime['stateSince'] = $now;
            $runtime['heatingStartedAt'] = $now;
            $runtime['probeSamples'] = [];
            $runtime['lastDecision'] = sprintf(
                'Probe confirmed useful solar heat: solar %.2f°C, tank %.2f°C, ΔT %.2f K >= %.2f K. Continue heating.',
                $validSolarTemperature,
                $tank,
                $delta,
                $deltaTOn
            );
            $runtime['pumpRequested'] = true;

            $this->WriteRuntimeData($runtime);
            $this->SetControllerStateVariable(self::STATE_HEATING);
            $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
            $this->SetPumpRequestedVariable(true);
            $this->DebugLog('State transition PROBE -> HEATING. ' . $runtime['lastDecision']);
            return;
        }

        $gateDecision = $this->EvaluateAutomaticProbeGate();
        $this->ApplyProbeGateSnapshot($gateDecision);
        $nextProbeDelaySeconds = (bool) ($gateDecision['allowed'] ?? false)
            ? max(60, (int) ($gateDecision['intervalSeconds'] ?? 60))
            : max(60, (int) ($gateDecision['recheckSeconds'] ?? 60));

        $runtime['state'] = self::STATE_IDLE;
        $runtime['stateSince'] = $now;
        $runtime['probeSamples'] = [];
        $runtime['nextProbeAt'] = $now + $nextProbeDelaySeconds;
        $runtime['lastPumpChangeAt'] = $now;
        $runtime['lastPumpOffAt'] = $now;
        $runtime['pumpRequested'] = false;
        $runtime['lastProbeGateStatus'] = (string) ($gateDecision['status'] ?? 'Next probe scheduling calculated.');
        $runtime['lastDecision'] = sprintf(
            'Probe found insufficient solar heat: solar %.2f°C, tank %.2f°C, ΔT %.2f K < %.2f K. Pump stopped. %s',
            $validSolarTemperature,
            $tank,
            $delta,
            $deltaTOn,
            $runtime['lastProbeGateStatus']
        );

        $this->CommandPump(false, 'Probe finished without sufficient temperature difference');
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(false);
        $this->DebugLog('State transition PROBE -> IDLE. ' . $runtime['lastDecision']);
    }

    private function HandleHeatingState(array $runtime, float $solar, float $tank, int $now): void
    {
        $delta = $solar - $tank;
        $this->SetValidSolarTemperatureVariable($solar);
        $this->SetTemperatureDifferenceVariable($delta);

        $this->CommandPump(true, 'Solar heating active');

        $heatingStartedAt = (int) ($runtime['heatingStartedAt'] ?? $now);
        $minimumHeatingRunSeconds = max(0, $this->ReadPropertyInteger('MinHeatingRunSeconds'));
        $elapsedHeating = $now - $heatingStartedAt;
        $deltaTOff = $this->ReadPropertyFloat('DeltaTOff');

        if ($elapsedHeating < $minimumHeatingRunSeconds) {
            $this->WriteRuntimeData($runtime);
            $this->DebugLog(
                'Heating active: minimum run time not yet reached (' .
                    $elapsedHeating . 's of ' . $minimumHeatingRunSeconds . 's).'
            );
            return;
        }

        if ($delta > $deltaTOff) {
            $this->WriteRuntimeData($runtime);
            $this->DebugLog(sprintf(
                'Heating continues: ΔT %.2f K > %.2f K.',
                $delta,
                $deltaTOff
            ));
            return;
        }

        $gateDecision = $this->EvaluateAutomaticProbeGate();
        $this->ApplyProbeGateSnapshot($gateDecision);
        $nextProbeDelaySeconds = (bool) ($gateDecision['allowed'] ?? false)
            ? max(60, (int) ($gateDecision['intervalSeconds'] ?? 60))
            : max(60, (int) ($gateDecision['recheckSeconds'] ?? 60));

        $runtime['state'] = self::STATE_IDLE;
        $runtime['stateSince'] = $now;
        $runtime['nextProbeAt'] = $now + $nextProbeDelaySeconds;
        $runtime['lastPumpChangeAt'] = $now;
        $runtime['lastPumpOffAt'] = $now;
        $runtime['pumpRequested'] = false;
        $runtime['lastProbeGateStatus'] = (string) ($gateDecision['status'] ?? 'Next probe scheduling calculated.');
        $runtime['lastDecision'] = sprintf(
            'Solar heating stopped: ΔT %.2f K <= %.2f K. %s',
            $delta,
            $deltaTOff,
            $runtime['lastProbeGateStatus']
        );

        $this->CommandPump(false, 'Temperature difference below stop threshold');
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetProbeGateStatusVariable((string) $runtime['lastProbeGateStatus']);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(false);
        $this->DebugLog('State transition HEATING -> IDLE. ' . $runtime['lastDecision']);
    }

    private function EnterTankLockout(array $runtime, float $tank): void
    {
        $now = time();
        $runtime['state'] = self::STATE_TANK_LOCKOUT;
        $runtime['stateSince'] = $now;
        $runtime['lastPumpChangeAt'] = $now;
        $runtime['lastPumpOffAt'] = $now;
        $runtime['pumpRequested'] = false;
        $runtime['probeSamples'] = [];
        $runtime['lastDecision'] = sprintf(
            'Tank maximum reached: %.2f°C >= %.2f°C. Pump stopped and solar charging locked out.',
            $tank,
            $this->ReadPropertyFloat('TankMaxStop')
        );

        $this->CommandPump(false, 'Tank maximum lockout');
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_TANK_LOCKOUT);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(false);
        $this->DebugLog('State transition -> TANK_MAX_LOCKOUT. ' . $runtime['lastDecision']);
    }

    private function HandleTankLockoutState(array $runtime, float $tank, int $now): void
    {
        $this->CommandPump(false, 'Tank lockout active');

        $tankMaxResume = $this->ReadPropertyFloat('TankMaxResume');
        if ($tank > $tankMaxResume) {
            $this->WriteRuntimeData($runtime);
            $this->DebugLog(sprintf(
                'Tank lockout remains active: tank %.2f°C > resume threshold %.2f°C.',
                $tank,
                $tankMaxResume
            ));
            return;
        }

        $minimumOffSeconds = max(0, $this->ReadPropertyInteger('MinOffSeconds'));
        $runtime['state'] = self::STATE_IDLE;
        $runtime['stateSince'] = $now;
        $runtime['nextProbeAt'] = $now + $minimumOffSeconds;
        $runtime['lastDecision'] = sprintf(
            'Tank cooled to %.2f°C <= %.2f°C. Lockout cleared; pump remains off until the next probe.',
            $tank,
            $tankMaxResume
        );

        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(false);
        $this->DebugLog('State transition TANK_MAX_LOCKOUT -> IDLE. ' . $runtime['lastDecision']);
    }

    private function EnterFault(array $runtime, string $reason): void
    {
        $now = time();
        $runtime['state'] = self::STATE_FAULT;
        $runtime['stateSince'] = $now;
        $runtime['faultReason'] = $reason;
        $runtime['lastPumpChangeAt'] = $now;
        $runtime['lastPumpOffAt'] = $now;
        $runtime['pumpRequested'] = false;
        $runtime['probeSamples'] = [];
        $runtime['lastDecision'] = 'FAULT: ' . $reason . ' Pump forced off.';

        $this->ForcePumpOffIfPossible('Runtime fault: ' . $reason);
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_FAULT);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetPumpRequestedVariable(false);
        $this->SetStatus(self::STATUS_RUNTIME_FAULT);
        $this->ErrorLog((string) $runtime['lastDecision']);
    }

    private function RecoverFromFaultIfSafe(array $runtime, float $tank): void
    {
        $tankEmergencyMax = $this->ReadPropertyFloat('TankEmergencyMax');
        $tankMaxResume = $this->ReadPropertyFloat('TankMaxResume');

        if ($tank >= $tankEmergencyMax) {
            $this->ForcePumpOffIfPossible('Fault remains active: emergency tank temperature still present');
            $this->DebugLog('Fault remains active because tank is still above the emergency threshold.');
            return;
        }

        $validationStatus = $this->ValidateConfiguration();
        if ($validationStatus !== self::STATUS_ACTIVE) {
            $this->ForcePumpOffIfPossible('Fault remains active: configuration invalid');
            $this->DebugLog('Fault remains active because configuration is invalid. Status=' . $validationStatus);
            return;
        }

        if ($tank > $tankMaxResume) {
            $runtime['state'] = self::STATE_TANK_LOCKOUT;
            $runtime['stateSince'] = time();
            $runtime['lastDecision'] = sprintf(
                'Fault cleared, but tank %.2f°C is still above resume threshold %.2f°C. Entering tank lockout.',
                $tank,
                $tankMaxResume
            );
            $this->WriteRuntimeData($runtime);
            $this->SetControllerStateVariable(self::STATE_TANK_LOCKOUT);
            $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
            $this->SetStatus(self::STATUS_ACTIVE);
            $this->DebugLog('Fault recovery transitioned to TANK_MAX_LOCKOUT.');
            return;
        }

        $now = time();
        $runtime['state'] = self::STATE_IDLE;
        $runtime['stateSince'] = $now;
        $runtime['faultReason'] = '';
        $runtime['nextProbeAt'] = $now + max(0, $this->ReadPropertyInteger('MinOffSeconds'));
        $runtime['lastDecision'] = 'Fault condition cleared; controller returned to IDLE.';
        $this->WriteRuntimeData($runtime);
        $this->SetControllerStateVariable(self::STATE_IDLE);
        $this->SetLastDecisionVariable((string) $runtime['lastDecision']);
        $this->SetStatus(self::STATUS_ACTIVE);
        $this->DebugLog('Fault cleared. State transition FAULT -> IDLE.');
    }

    private function ValidateConfiguration(): int
    {
        $solarVariableID = $this->ReadPropertyInteger('SolarTemperatureVariableID');
        $tankVariableID = $this->ReadPropertyInteger('TankTemperatureVariableID');
        $pumpVariableID = $this->ReadPropertyInteger('PumpSwitchVariableID');

        if ($solarVariableID <= 0 || $tankVariableID <= 0 || $pumpVariableID <= 0) {
            return self::STATUS_CONFIG_INCOMPLETE;
        }

        if (
            !IPS_VariableExists($solarVariableID) ||
            !IPS_VariableExists($tankVariableID) ||
            !IPS_VariableExists($pumpVariableID)
        ) {
            return self::STATUS_CONFIG_INCOMPLETE;
        }

        if (!$this->IsNumericVariable($solarVariableID) || !$this->IsNumericVariable($tankVariableID)) {
            return self::STATUS_VARIABLE_TYPE_INVALID;
        }

        if (!$this->IsBooleanVariable($pumpVariableID)) {
            return self::STATUS_VARIABLE_TYPE_INVALID;
        }

        if (!HasAction($pumpVariableID)) {
            return self::STATUS_PUMP_ACTION_MISSING;
        }

        $deltaTOn = $this->ReadPropertyFloat('DeltaTOn');
        $deltaTOff = $this->ReadPropertyFloat('DeltaTOff');
        $tankMaxStop = $this->ReadPropertyFloat('TankMaxStop');
        $tankMaxResume = $this->ReadPropertyFloat('TankMaxResume');
        $tankEmergencyMax = $this->ReadPropertyFloat('TankEmergencyMax');
        $probeRunSeconds = $this->ReadPropertyInteger('ProbeRunSeconds');
        $probeEvaluationWindowSeconds = $this->ReadPropertyInteger('ProbeEvaluationWindowSeconds');

        if ($deltaTOn <= $deltaTOff) {
            return self::STATUS_PARAMETER_INVALID;
        }

        if ($tankMaxResume >= $tankMaxStop) {
            return self::STATUS_PARAMETER_INVALID;
        }

        if ($tankEmergencyMax <= $tankMaxStop) {
            return self::STATUS_PARAMETER_INVALID;
        }

        if ($probeEvaluationWindowSeconds > $probeRunSeconds) {
            return self::STATUS_PARAMETER_INVALID;
        }

        $useRadiationGate = $this->ReadPropertyBoolean('UseSolarRadiationGate');
        $radiationVariableID = $this->ReadPropertyInteger('SolarRadiationVariableID');
        if ($useRadiationGate) {
            if ($radiationVariableID <= 0 || !IPS_VariableExists($radiationVariableID)) {
                return self::STATUS_CONFIG_INCOMPLETE;
            }
            if (!$this->IsNumericVariable($radiationVariableID)) {
                return self::STATUS_VARIABLE_TYPE_INVALID;
            }

            $radiationProbeThreshold = $this->ReadPropertyFloat('RadiationProbeThreshold');
            $radiationMediumThreshold = $this->ReadPropertyFloat('RadiationMediumThreshold');
            $radiationHighThreshold = $this->ReadPropertyFloat('RadiationHighThreshold');
            if (
                $radiationProbeThreshold < 0.0 ||
                $radiationMediumThreshold <= $radiationProbeThreshold ||
                $radiationHighThreshold <= $radiationMediumThreshold
            ) {
                return self::STATUS_PARAMETER_INVALID;
            }

            if (
                $this->ReadPropertyInteger('RadiationBelowThresholdRecheckMinutes') < 1 ||
                $this->ReadPropertyInteger('RadiationLowProbeIntervalMinutes') < 1 ||
                $this->ReadPropertyInteger('RadiationMediumProbeIntervalMinutes') < 1 ||
                $this->ReadPropertyInteger('RadiationHighProbeIntervalMinutes') < 1
            ) {
                return self::STATUS_PARAMETER_INVALID;
            }
        }

        $useIlluminanceGate = $this->ReadPropertyBoolean('UseIlluminanceGate');
        $illuminanceVariableID = $this->ReadPropertyInteger('IlluminanceVariableID');
        if ($useIlluminanceGate) {
            if ($illuminanceVariableID <= 0 || !IPS_VariableExists($illuminanceVariableID)) {
                return self::STATUS_CONFIG_INCOMPLETE;
            }
            if (!$this->IsNumericVariable($illuminanceVariableID)) {
                return self::STATUS_VARIABLE_TYPE_INVALID;
            }
            if ($this->ReadPropertyFloat('IlluminanceProbeThreshold') < 0.0) {
                return self::STATUS_PARAMETER_INVALID;
            }
        }

        return self::STATUS_ACTIVE;
    }

    private function IsNumericVariable(int $variableID): bool
    {
        $variable = IPS_GetVariable($variableID);
        $type = (int) ($variable['VariableType'] ?? -1);
        return $type === 1 || $type === 2;
    }

    private function IsBooleanVariable(int $variableID): bool
    {
        $variable = IPS_GetVariable($variableID);
        return (int) ($variable['VariableType'] ?? -1) === 0;
    }

    private function ReadTemperatureVariable(int $variableID): ?float
    {
        if ($variableID <= 0 || !IPS_VariableExists($variableID)) {
            return null;
        }

        $value = GetValue($variableID);
        if (!is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function ReadNumericVariableValue(int $variableID): ?float
    {
        if ($variableID <= 0 || !IPS_VariableExists($variableID)) {
            return null;
        }

        $value = GetValue($variableID);
        if (!is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private function EvaluateAutomaticProbeGate(): array
    {
        $standardProbeIntervalSeconds = max(60, $this->ReadPropertyInteger('ProbeIntervalMinutes') * 60);
        $useRadiationGate = $this->ReadPropertyBoolean('UseSolarRadiationGate');
        $useIlluminanceGate = $this->ReadPropertyBoolean('UseIlluminanceGate');

        $radiation = $useRadiationGate
            ? $this->ReadNumericVariableValue($this->ReadPropertyInteger('SolarRadiationVariableID'))
            : null;
        $illuminance = $useIlluminanceGate
            ? $this->ReadNumericVariableValue($this->ReadPropertyInteger('IlluminanceVariableID'))
            : null;

        $allowed = true;
        $statusParts = [];
        $intervalSeconds = $standardProbeIntervalSeconds;
        $recheckSeconds = max(60, $this->ReadPropertyInteger('RadiationBelowThresholdRecheckMinutes') * 60);

        if ($useRadiationGate) {
            $threshold = $this->ReadPropertyFloat('RadiationProbeThreshold');
            $medium = $this->ReadPropertyFloat('RadiationMediumThreshold');
            $high = $this->ReadPropertyFloat('RadiationHighThreshold');

            if ($radiation === null) {
                $allowed = false;
                $statusParts[] = 'solar radiation value unavailable';
            } elseif ($radiation < $threshold) {
                $allowed = false;
                $statusParts[] = sprintf('radiation %.1f W/m² below threshold %.1f W/m²', $radiation, $threshold);
            } else {
                if ($radiation >= $high) {
                    $band = 'high';
                    $intervalMinutes = $this->ReadPropertyInteger('RadiationHighProbeIntervalMinutes');
                } elseif ($radiation >= $medium) {
                    $band = 'medium';
                    $intervalMinutes = $this->ReadPropertyInteger('RadiationMediumProbeIntervalMinutes');
                } else {
                    $band = 'low';
                    $intervalMinutes = $this->ReadPropertyInteger('RadiationLowProbeIntervalMinutes');
                }

                $intervalSeconds = max(60, $intervalMinutes * 60);
                $statusParts[] = sprintf(
                    'radiation %.1f W/m² in %s band; automatic probe interval %d min',
                    $radiation,
                    $band,
                    $intervalMinutes
                );
            }
        }

        if ($useIlluminanceGate) {
            $luxThreshold = $this->ReadPropertyFloat('IlluminanceProbeThreshold');
            if ($illuminance === null) {
                $allowed = false;
                $statusParts[] = 'illuminance value unavailable';
            } elseif ($illuminance < $luxThreshold) {
                $allowed = false;
                $statusParts[] = sprintf('illuminance %.0f lx below threshold %.0f lx', $illuminance, $luxThreshold);
            } else {
                $statusParts[] = sprintf('illuminance %.0f lx >= threshold %.0f lx', $illuminance, $luxThreshold);
            }
        }

        if (!$useRadiationGate && !$useIlluminanceGate) {
            $status = sprintf('Weather probe gate disabled; standard automatic probe interval %d min.', (int) ($standardProbeIntervalSeconds / 60));
        } elseif ($allowed) {
            $status = 'Weather probe gate open: ' . implode('; ', $statusParts) . '.';
        } else {
            $status = sprintf(
                'Automatic probe skipped: %s. Next weather-gate check in %d min.',
                implode('; ', $statusParts),
                (int) ($recheckSeconds / 60)
            );
        }

        return [
            'allowed' => $allowed,
            'intervalSeconds' => $intervalSeconds,
            'recheckSeconds' => $recheckSeconds,
            'status' => $status,
            'radiation' => $radiation,
            'illuminance' => $illuminance
        ];
    }

    private function ApplyProbeGateSnapshot(array $gateDecision): void
    {
        $this->SetProbeGateStatusVariable((string) ($gateDecision['status'] ?? 'Probe gate status unavailable.'));

        if (isset($gateDecision['radiation']) && is_numeric($gateDecision['radiation'])) {
            $this->SetLastSolarRadiationVariable((float) $gateDecision['radiation']);
        }

        if (isset($gateDecision['illuminance']) && is_numeric($gateDecision['illuminance'])) {
            $this->SetLastIlluminanceVariable((float) $gateDecision['illuminance']);
        }
    }

    private function CommandPump(bool $turnOn, string $reason): void
    {
        $pumpVariableID = $this->ReadPropertyInteger('PumpSwitchVariableID');
        if ($pumpVariableID <= 0 || !IPS_VariableExists($pumpVariableID)) {
            $this->DebugLog('Pump command skipped: pump variable unavailable. Desired=' . ($turnOn ? 'ON' : 'OFF') . '.');
            return;
        }

        if (!HasAction($pumpVariableID)) {
            $this->WarningLog('Pump command skipped: variable ' . $pumpVariableID . ' has no action.');
            return;
        }

        $pumpOnValue = $this->ReadPropertyBoolean('PumpOnValue');
        $actionValue = $turnOn ? $pumpOnValue : !$pumpOnValue;
        $currentValue = (bool) GetValue($pumpVariableID);

        if ($currentValue === $actionValue) {
            $this->SetPumpRequestedVariable($turnOn);
            $this->DebugLog(
                'Pump already in requested state ' . ($turnOn ? 'ON' : 'OFF') .
                    '. Reason=' . $reason . '.'
            );
            return;
        }

        $this->DebugLog(
            'RequestAction pump command ' . ($turnOn ? 'ON' : 'OFF') .
                ' using action value ' . ($actionValue ? 'TRUE' : 'FALSE') .
                '. Reason=' . $reason . '.'
        );

        RequestAction($pumpVariableID, $actionValue);
        $this->SetPumpRequestedVariable($turnOn);
    }

    private function ForcePumpOffIfPossible(string $reason): void
    {
        $pumpVariableID = $this->ReadPropertyInteger('PumpSwitchVariableID');
        if ($pumpVariableID <= 0 || !IPS_VariableExists($pumpVariableID) || !HasAction($pumpVariableID)) {
            $this->DebugLog('Pump off request skipped: no usable pump action. Reason=' . $reason . '.');
            $this->SetPumpRequestedVariable(false);
            return;
        }

        $this->CommandPump(false, $reason);
        $this->SetPumpRequestedVariable(false);
    }

    private function GetDefaultRuntimeData(): array
    {
        return [
            'state' => self::STATE_IDLE,
            'stateSince' => 0,
            'nextProbeAt' => 0,
            'probeStartedAt' => 0,
            'heatingStartedAt' => 0,
            'lastPumpChangeAt' => 0,
            'lastPumpOffAt' => 0,
            'pumpRequested' => false,
            'probeSamples' => [],
            'faultReason' => '',
            'manualProbeRequested' => false,
            'lastProbeGateStatus' => 'Probe gate not yet evaluated.',
            'lastDecision' => 'Controller created; waiting for configuration.'
        ];
    }

    private function GetRuntimeData(): array
    {
        $raw = $this->ReadAttributeString('RuntimeData');
        $decoded = json_decode($raw, true);

        if (!is_array($decoded)) {
            return $this->GetDefaultRuntimeData();
        }

        return array_merge($this->GetDefaultRuntimeData(), $decoded);
    }

    private function WriteRuntimeData(array $runtime): void
    {
        $this->WriteAttributeString('RuntimeData', json_encode($runtime));
    }

    private function SetControllerStateVariable(string $value): void
    {
        SetValue($this->GetIDForIdent('ControllerState'), $value);
    }

    private function SetLastDecisionVariable(string $value): void
    {
        SetValue($this->GetIDForIdent('LastDecision'), $value);
    }

    private function SetPumpRequestedVariable(bool $value): void
    {
        SetValue($this->GetIDForIdent('PumpRequested'), $value);
    }

    private function SetValidSolarTemperatureVariable(float $value): void
    {
        SetValue($this->GetIDForIdent('ValidSolarTemperature'), $value);
    }

    private function SetTemperatureDifferenceVariable(float $value): void
    {
        SetValue($this->GetIDForIdent('TemperatureDifference'), $value);
    }

    private function SetProbeGateStatusVariable(string $value): void
    {
        SetValue($this->GetIDForIdent('ProbeGateStatus'), $value);
    }

    private function SetLastSolarRadiationVariable(float $value): void
    {
        SetValue($this->GetIDForIdent('LastSolarRadiation'), $value);
    }

    private function SetLastIlluminanceVariable(float $value): void
    {
        SetValue($this->GetIDForIdent('LastIlluminance'), $value);
    }

    private function DebugLog(string $message): void
    {
        if ($this->ReadPropertyBoolean('Debug')) {
            $this->LogMessage($message, KL_MESSAGE);
        }
    }

    private function WarningLog(string $message): void
    {
        $this->LogMessage($message, KL_WARNING);
    }

    private function ErrorLog(string $message): void
    {
        $this->LogMessage($message, KL_ERROR);
    }
}
