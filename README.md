# Zabbix Switch Visual（自定义修改版）

[English](README_en.md)

> **原作者与出处**
>
> - 原作者：[@X-Mars](https://github.com/X-Mars)
> - 原项目模块：[X-Mars/zabbix_modules / zabbix_switch_visual](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual)
> - 本仓库由 [@a786000980-jpg](https://github.com/a786000980-jpg) 在原作者项目基础上，根据自定义运维需求修改并重新发布，**不是原作者维护的版本**。原作者不承担本修改版的问题支持。
> - 上游致谢：[Mauro Serafini 的 Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget)，相关署名予以保留。

本仓库包含 `zabbix_switch_visual` 模块与 `zabbix-no-slideshow` 运维脚本：前者以机箱面板形式展示 RJ45/SFP 端口状态、速率、双向流量、错误包与告警，并提供汇总栏和悬浮详情；后者用于禁用 Zabbix 8.0 仪表盘的幻灯片自动轮播。

## 模块

- [zabbix_switch_visual](./zabbix_switch_visual/) — 当前版本 **1.8.26**
  - [中文文档](./zabbix_switch_visual/README.md) · [English](./zabbix_switch_visual/README_en.md) · [变更记录](./zabbix_switch_visual/CHANGELOG.md) · [部署说明](./zabbix_switch_visual/DEPLOY.md)

![交换机面板效果预览](./zabbix_switch_visual/images/1.png)

更多实际环境截图见 [模块文档](./zabbix_switch_visual/README.md)。

## 运维脚本：禁用仪表盘幻灯片播放（仅 Zabbix 8.0）

- [完整操作手册](./zabbix-no-slideshow/README.md)（适用版本、备份、应用、回滚、验证与排错）
- 脚本：`zabbix-no-slideshow/zabbix-no-slideshow-v2.sh`

```bash
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh -c   # 只检查状态，不改动
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh      # 应用禁用
sudo bash zabbix-no-slideshow/zabbix-no-slideshow-v2.sh -r   # 回滚（不恢复数据库 auto_start）
```

采用 CSS 隐藏按钮、JS 禁用自动播放、数据库 `auto_start=0` 三层机制。**仅支持 Zabbix 8.0，6.x / 7.x 请勿使用。**

## 相对原项目的主要修改

- 模块级中文本地化，中文界面下标签、悬浮提示与汇总栏自动显示中文。
- 修复部分交换机不显示品牌标记与型号：同前缀监控项按最小 `itemid` 稳定取值，`lastvalue` 为空时回退读取历史值（适配 Zabbix 8.0 文本项）。
- 告警按严重性分级染色：严重/灾难标红、警告/一般严重标黄、链路 Down 保持灰色。
- 悬浮提示利用率改为双向显示（↓接收% ↑发送%），修复发送方向打满却显示 0% 的问题。
- 修正流量单位/“每秒变化”预处理识别，避免 8 倍偏差；错误包累计计数器不再被误判为错误率。
- 堆叠/多槽位设备以完整接口名作为端口身份，避免端口互相覆盖。
- 修正离线时长计算，并区分“离线时长”与“告警持续”。
- 端口拖拽排序持久化；`install.sh` 适配整仓 clone 与独立目录两种部署方式。

完整修复清单见 [CHANGELOG.md](./zabbix_switch_visual/CHANGELOG.md)。

## 兼容性

- Zabbix 6.0.x（需将 `manifest_version` 改为 1.0）
- Zabbix 7.0.x / 7.4.x / 8.0.x（manifest_version = 2.0）

## 快速安装

```bash
# Zabbix 7.4 / 8.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/ui/modules/

# Zabbix 6.0 / 7.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/modules/

# Zabbix 6.0 需要适配清单版本
sed -i 's/"manifest_version": 2.0/"manifest_version": 1.0/' /usr/share/zabbix/modules/zabbix_switch_visual/manifest.json
```

随后在 Zabbix Web **管理 → 模块** 中扫描目录并启用 “Switch Visual Panel”，再在仪表盘中添加该组件。详细配置见模块 [README](./zabbix_switch_visual/README.md)。

## 许可证

本项目采用 **GNU General Public License v2.0（GPL-2.0）**，与上游 Zabbix / X-Mars 模块声明的 Zabbix 许可证条款保持一致。完整条款见仓库根目录 [LICENSE](./LICENSE)，Zabbix 官方说明见 https://www.zabbix.com/license 。

- 原作者：[@X-Mars](https://github.com/X-Mars)（[原项目模块](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual)）
- 上游致谢：[Mauro Serafini / Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget)
- 本修改版维护者：[@a786000980-jpg](https://github.com/a786000980-jpg)

分发、修改或再发布时请保留上述署名及 `LICENSE` 文件。本修改版由维护者自行支持，原作者不承担支持责任。
