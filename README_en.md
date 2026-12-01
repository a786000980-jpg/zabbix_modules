# Zabbix Switch Visual (customized fork)

[中文](README.md)

> **Origin and attribution**
>
> - Original author: [@X-Mars](https://github.com/X-Mars)
> - Upstream module: [X-Mars/zabbix_modules / zabbix_switch_visual](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual)
> - This repository is maintained by [@a786000980-jpg](https://github.com/a786000980-jpg) and contains modifications made for custom operational requirements. It is **not maintained by the original author**, who does not provide support for this fork.
> - Upstream credit: [Mauro Serafini's Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget). That attribution is retained.

This repository contains the `zabbix_switch_visual` module and a `zabbix-no-slideshow` ops script: the widget renders switch ports as a physical chassis panel with RJ45/SFP status, speed, bidirectional traffic, errors, problems, a summary bar and hover details; the script disables dashboard slideshow auto-play on Zabbix 8.0.

## Module

- [zabbix_switch_visual](./zabbix_switch_visual/) — version **1.8.26**
  - [Chinese docs](./zabbix_switch_visual/README.md) · [English docs](./zabbix_switch_visual/README_en.md) · [Changelog](./zabbix_switch_visual/CHANGELOG.md) · [Deployment](./zabbix_switch_visual/DEPLOY.md)

## Ops script: disable dashboard slideshow (Zabbix 8.0 only)

- [Full operation manual](./zabbix-no-slideshow/README.md) (compatibility, backup, apply, rollback, verification and troubleshooting)
- Script: `zabbix-no-slideshow/zabbix-no-slideshow-v2.sh`

```bash
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh -c   # status check only
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh      # apply
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh -r   # rollback (does not restore DB auto_start)
```

It hides the slideshow button via CSS, disables auto-play in JavaScript and sets `auto_start=0` in the database. **Zabbix 8.0 only; do not use on 6.x / 7.x.**

## Main changes from upstream

- Module-level Chinese localization for labels, hover details and the summary bar.
- Fixed missing brand marks / models on some switches: deterministic lowest-itemid selection for shared key prefixes and a history fallback when `lastvalue` is empty (Zabbix 8.0 text items).
- Severity-based problem colouring: red for high/disaster, amber for warning/average, gray for link-down ports.
- Bidirectional utilization display (↓RX% ↑TX%) instead of receive-only.
- Traffic unit and "change per second" preprocessing detection fixes; raw error counters no longer treated as error rates.
- Full interface names used as port identity for stacked / multi-slot devices.
- Correct down-duration calculation, with "down for" and "problem for" separated.
- Persistent drag-and-drop port ordering; `install.sh` adapted for both full-repo clones and standalone directories.

See [CHANGELOG.md](./zabbix_switch_visual/CHANGELOG.md) for the complete fix list.

## Compatibility

- Zabbix 6.0.x (set `manifest_version` to 1.0)
- Zabbix 7.0.x / 7.4.x / 8.0.x (manifest_version 2.0)

## Quick install

```bash
# Zabbix 7.4 / 8.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/ui/modules/

# Zabbix 6.0 / 7.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/modules/

# Zabbix 6.0 only
sed -i 's/"manifest_version": 2.0/"manifest_version": 1.0/' /usr/share/zabbix/modules/zabbix_switch_visual/manifest.json
```

Then scan and enable **Switch Visual Panel** under Administration → Modules, and add the widget to a dashboard. See the module [README](./zabbix_switch_visual/README.md) for details.

## License

This project is licensed under the **GNU General Public License v2.0 (GPL-2.0)**, consistent with the Zabbix license terms declared by the upstream Zabbix / X-Mars modules. The full text is in the root [LICENSE](./LICENSE); see also https://www.zabbix.com/license .

- Original author: [@X-Mars](https://github.com/X-Mars) ([upstream module](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual))
- Upstream credit: [Mauro Serafini / Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget)
- Fork maintainer: [@a786000980-jpg](https://github.com/a786000980-jpg)

Redistribution or modification must retain this attribution and the `LICENSE` file. This fork is supported by its maintainer, not by the original author.
