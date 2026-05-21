# Solar Hot Water Pump Control

IP-Symcon module for controlling a solar thermal hot-water pump where the collector temperature sensor is installed in the basement and therefore only becomes representative after the pump has run for a short probe cycle.

## Version 1.1.3

This version keeps the v1.1.1 persistence fix and improves the configuration form readability by shortening long headings and field captions that were truncated in the IP-Symcon UI. No control logic was changed.

## Main features

- Select input/output variables from the IP-Symcon object tree:
  - Solar circuit temperature
  - Hot water tank temperature
  - KNX pump switch variable
  - Optional solar radiation variable in W/m²
  - Optional illuminance variable in lux
- Controls the selected pump switch using `RequestAction()`.
- Uses a timer-driven state machine:
  - `IDLE`
  - `PROBE`
  - `HEATING`
  - `TANK_MAX_LOCKOUT`
  - `FAULT`
- Performs active probe cycles to refresh the delayed solar temperature.
- Supports optional weather-station probe gating:
  - Do not start automatic probes below configurable radiation/lux thresholds.
  - Use different probe intervals for low, medium, and high solar radiation.
- Keeps active heating controlled by real water temperatures, not by radiation alone.
- Provides switchable debug logging.
- Exposes runtime variables:
  - Controller State
  - Last Decision
  - Pump Requested
  - Valid Solar Temperature
  - Temperature Difference
  - Probe Gate Status
  - Last Solar Radiation
  - Last Illuminance

## Important safety note

This module is a software controller. The solar thermal system itself must still have proper hydraulic and thermal safety devices, including expansion vessel, pressure relief, correct pump/valve design, and scalding protection where required.


## v1.1.3

- Fixed weather-gate form persistence by adding explicit onChange property writes to the weather-station trigger fields.
- No control-logic changes.
