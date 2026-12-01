# Zabbix Switch Visual Panel

[中文](README.md)

> **Origin and attribution**
>
> - Original author: [@X-Mars](https://github.com/X-Mars). Upstream module: [X-Mars/zabbix_modules / zabbix_switch_visual](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual).
> - This fork is maintained by [@a786000980-jpg](https://github.com/a786000980-jpg) and has been modified for custom operational requirements. It is **not maintained by the original author**. Changes include Chinese localization, severity-based problem colouring, bidirectional utilization display, traffic-unit and error-counter fixes, stack-member port identity, down-duration calculation and deployment script adaptation; see [CHANGELOG.md](CHANGELOG.md).
> - The upstream project credits [Mauro Serafini's Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget); that attribution is retained here. Please report issues to this repository, not to the original author.

A Zabbix dashboard widget that renders switch ports as a physical chassis panel. It auto-detects vendor, model, port count and media type, colours ports from item values and active problems, and shows bidirectional traffic sparklines and hover details.

## Compatibility

- Zabbix 6.0.x (set `manifest_version` to 1.0)
- Zabbix 7.0.x / 7.4.x / 8.0.x (manifest_version 2.0)

Current version: **1.8.24**. See [CHANGELOG.md](CHANGELOG.md) for the fix history.

## Features

- Auto-detection of vendor, model, port count, SNMP index offset and RJ45/SFP media; manual mode is also available.
- Severity-based problem colouring: priority ≥4 red (fault), 2–3 amber (warning), 0–1 unchanged. Link-down ports stay gray.
- Speed colouring for up ports (1G green, 100M yellow-green, 10G blue).
- Manual port aliases and drag-and-drop ordering, persisted in `data/order_<uid>.json`.
- Stack member support: full interface names are used as port identity, so `GigabitEthernet1/0/10` and `GigabitEthernet2/0/10` do not overwrite each other.
- Per-port RX/TX sparklines, global traffic chart and peak values.
- Hover details: type, status, speed, RX/TX rates, **bidirectional utilization (↓RX% ↑TX%)**, error rate, down/problem duration, duplex, SFP optical power and PoE status.
- Summary bar: port counts, uptime, serial, CPU, memory, temperature (maximum of multiple sensors, all shown on hover), PoE power/capacity and fan status.
- Built-in EN → zh_CN translation: labels switch to Chinese automatically when the frontend user language starts with `zh`.

## Screenshots

![Qianxin NSG5500 panel](images/1.png)

Figure 1: Qianxin NSG5500 firewall, 10-port chassis with summary bar (ports 5/10, uptime, temperature).

![Sangfor AD panel](images/2.png)

Figure 2: Sangfor AD appliance, 8-port panel with port labels and speed colouring.

![28-port switch panel](images/3.png)

Figure 3: 28-port switch in a two-row layout, with CPU, memory, temperature and fan summary.

![Port hover details](images/4.png)

Figure 4: Hover details for `GigabitEthernet1/0/38` showing RJ45 type, warning status, 1 Gbps speed, 0 bps RX / 976.5 Mbps TX, TX utilization 97.65% and the active "bandwidth utilization high" problem.

## Installation

```bash
# Zabbix 6.0 / 7.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/modules/

# Zabbix 7.4 / 8.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/ui/modules/
```

For Zabbix 6.0, change the manifest version:

```bash
sed -i 's/"manifest_version": 2.0/"manifest_version": 1.0/' /usr/share/zabbix/modules/zabbix_switch_visual/manifest.json
```

For a standalone deployment, copy `zabbix_switch_visual/` into the frontend modules directory and run `bash install.sh`. The script uses its own directory as the module path (or accepts an explicit path argument), creates `data/`, sets `www-data` ownership and resets PHP opcache.

Then open **Administration → Modules**, scan the directory and enable **Switch Visual Panel**.

## Widget configuration

| Group | Field | Default | Notes |
|---|---|---|---|
| Basic | Host groups / Host | empty | Host is single-select; one host per widget simplifies drag ordering |
| Ports | BW In / BW Out item pattern | `ifInOctets[*]` / `ifOutOctets[*]` | Auto-detection also handles `net.if.in[`, `ifHCInOctets[` and similar prefixes |
| Ports | Bandwidth items deliver bits/sec | off | Default assumes bytes/sec; enable to skip multiplying by 8 |
| Ports | Status / Speed item pattern | `ifOperStatus[*]` / `ifHighSpeed[*]` | Used for link state and port colour |
| Ports | Errors In / Out pattern | `ifInErrors[*]` / `ifOutErrors[*]` | Only items with "Change per second" preprocessing take part in colouring |
| Ports | Error warning / critical threshold | 1 / 10 per second | Raw cumulative counters are shown in hover only |
| Ports | Alias / PoE / Duplex / SFP optical patterns | empty | Optional fields |
| Appearance | Port shape / RJ45 count / RJ45 position / SFP count | metal / 24 / front / 0 | Auto-detection takes precedence |
| Appearance | Rows / Invert / Sequential | 2 / off / off | Use invert for Huawei-style ordering, sequential for 1–24 / 25–48 |
| Appearance | Zoom / Aliases / Port index start | 100% / empty / 1 | Reduce zoom (e.g. 66%) if the panel scrolls internally |
| System | Uptime / Serial / Model / CPU / Memory / Temperature keys | empty | Multiple temperature sensors show the maximum |
| System | Temp threshold / PoE total / PoE capacity / Fan pattern / Fan OK value | 0 / empty / empty / empty / 3 | Fan OK value depends on the vendor MIB |
| Display | Auto-detect / Summary bar / Excluded ports | on / on / empty | Exclusions accept substrings, numeric indexes and wildcards such as `mgmt*` |
| Display | Port numbers / Labels / Sparkline window / Utilization threshold | on / on / 30 min / 80% | Threshold affects hints, not Zabbix triggers |

## Item requirements

- Interface item names or `interface` tags must contain the interface name, e.g. `Interface GigabitEthernet1/0/10: Incoming traffic`.
- Bandwidth items are treated as bytes/sec unless the bits/sec option is enabled.
- Error counters are compared with rate thresholds only when "Change per second" (ZBX_PREPROC_DELTA_SPEED = 10) preprocessing is configured.
- `data/` must be writable by the frontend user for drag ordering to persist.

## License

This module is licensed under **GPL-2.0**, consistent with the upstream Zabbix license terms. The full text is in the repository root [LICENSE](../LICENSE); see also https://www.zabbix.com/license . Redistribution must retain the attribution to [@X-Mars](https://github.com/X-Mars) and upstream [Mauro Serafini](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget). This fork is maintained by [@a786000980-jpg](https://github.com/a786000980-jpg).
