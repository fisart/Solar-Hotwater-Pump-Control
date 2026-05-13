# Solar Hot Water Pump Control for IP-Symcon

## Purpose
This module controls a solar thermal circulation pump when the collector/supply temperature is measured in the basement and is only reliable after the pump has run for a short probe cycle.

## Core behavior
- Selects the solar temperature variable, tank temperature variable, and KNX pump switch variable from the IP-Symcon object tree.
- Controls the KNX pump switch via `RequestAction(...)`.
- Runs periodic probe cycles while idle to obtain a fresh solar temperature reading.
- Continues into heating mode only if the validated solar temperature is above the tank temperature by the configured start differential.
- Stops heating when the differential drops below the configured stop threshold.
- Enforces a tank maximum temperature lockout.
- Enforces an emergency maximum temperature fault/off state.
- Supports minimum run/off times to reduce pump cycling.
- Provides optional debug logging via the instance form.

## Files
- `library.json`
- `SolarHotWaterPumpControl/module.json`
- `SolarHotWaterPumpControl/module.php`
- `SolarHotWaterPumpControl/form.json`
- `SolarHotWaterPumpControl/locale.json`

## Default parameters
- DeltaT ON: 8.0 K
- DeltaT OFF: 4.0 K
- Tank max stop: 65.0 °C
- Tank max resume: 62.0 °C
- Tank emergency max: 70.0 °C
- Probe interval: 10 min
- Probe runtime: 60 s
- Probe evaluation window: final 20 s
- Minimum heating run: 180 s
- Minimum off time: 300 s
- Controller loop: 5 s

## Installation
1. Copy the full folder structure into your IP-Symcon module development location or publish it as a repository.
2. Add the library in the IP-Symcon Module Control.
3. Create an instance of `SolarHotWaterPumpControl`.
4. In the configuration form:
   - Select the solar circuit temperature variable.
   - Select the tank temperature variable.
   - Select the boolean KNX switch variable for the pump.
   - Confirm whether RequestAction TRUE means pump ON.
   - Review temperature and probe parameters.
   - Enable automatic control.
5. Apply changes.

## Public module functions
- `SHWPC_Tick($InstanceID)`
- `SHWPC_RunProbeNow($InstanceID)`
- `SHWPC_ResetController($InstanceID)`

## Notes
- The controller installs disabled by default for safety.
- The pump variable must be a boolean variable with a usable action. The module verifies this with `HasAction(...)`.
- Debug output is written with `$this->LogMessage(..., KL_MESSAGE)` only when debug logging is enabled.
- Safety warnings/errors use warning/error log types.
