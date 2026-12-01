# Zabbix Switch Visual Panel（交换机可视化面板）

[English](README_en.md)

> **来源与署名**
>
> - 原作者：[@X-Mars](https://github.com/X-Mars)，原项目模块：[X-Mars/zabbix_modules / zabbix_switch_visual](https://github.com/X-Mars/zabbix_modules/tree/master/zabbix_switch_visual)
> - 本模块由 [@a786000980-jpg](https://github.com/a786000980-jpg) 在原作者项目基础上，根据自定义运维需求修改而来，**并非原作者维护的版本**。修改内容包括中文本地化、告警严重性分级染色、双向利用率显示、流量单位/错误包判定修复、堆叠端口身份识别、离线时长计算与部署脚本适配等，详见 [CHANGELOG.md](CHANGELOG.md)。
> - 原项目致谢：[Mauro Serafini 的 Zabbix Switch Visual Widget](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget)，本仓库保留该上游署名。问题请反馈至本仓库，原作者不承担本修改版的维护责任。

以交换机机箱面板形式展示端口状态的 Zabbix 仪表盘组件。支持自动识别端口数量、厂商与介质类型，结合监控项和活动告警对端口着色，并提供上下行流量迷你图与端口悬浮详情。

## ✨ 版本兼容性

- ✅ Zabbix 6.0.x（需将 `manifest_version` 改为 1.0）
- ✅ Zabbix 7.0.x / 7.4.x（manifest_version = 2.0）
- ✅ Zabbix 8.0.x（manifest_version = 2.0）

当前版本：**1.8.26**。历史修复记录见 [CHANGELOG.md](CHANGELOG.md) 与 [DEPLOY.md](DEPLOY.md)。

## 功能特性

### 端口与状态

- **自动识别**：从主机监控项自动推断端口数量、厂商、型号、端口索引偏移与 RJ45 / SFP 介质类型；也可切换为手动模式。
- **告警分级染色**：活动告警按严重性着色——严重性 ≥4（严重/灾难）为红色·故障，2–3（警告/一般严重）为黄色·告警，0–1 不改变颜色；链路 Down 的端口保持灰色离线。
- **速率着色**：在线端口按速率区分（1G 绿、100M 黄绿、10G 蓝），离线/故障状态优先。
- **端口别名与排序**：支持手动别名（`1=上联, 4-6=VLAN1`）与拖拽调整面板顺序，顺序保存到 `data/order_<uid>.json`。
- **堆叠与槽位**：使用完整接口名作为端口身份，避免 `GigabitEthernet1/0/10` 与 `GigabitEthernet2/0/10` 互相覆盖。

### 流量与悬浮详情

- 每个端口显示 RX/TX 双向迷你图，并展示全局汇总流量与峰值。
- 悬浮提示包含：类型、状态、速率、接收/发送速率、**双向利用率（↓接收% ↑发送%）**、错误包、离线时长 / 告警持续、双工模式、SFP 收发光功率、PoE 供电状态。
- 利用率按配置阈值（默认 80%）提示，双向分别计算，避免发送方向打满而显示 0% 的矛盾。

### 汇总栏

可显示端口统计（在线/离线/总数）、运行时间、序列号、CPU 使用率、内存使用率、温度（多传感器取最高值，悬浮显示全部）、PoE 功耗与容量、风扇状态。

### 中文本地化

`includes/Translation.php` 提供模块级英转中字典。当前前端用户语言以 `zh` 开头（如 `zh_CN`）时，组件表单标签、悬浮提示与汇总栏自动显示中文。

## 效果截图

以下截图来自实际 Zabbix 仪表盘环境，展示不同厂商设备、端口布局与悬浮详情。

![奇安信 NSG5500 面板](images/1.png)

图 1：奇安信 NSG5500 智能防火墙，10 口机箱面板；汇总栏显示端口 5/10、运行时间 23385 天 18 小时、温度 56°C，绿色为在线端口、灰色为离线端口。

![深信服 AD 面板](images/2.png)

图 2：深信服 AD 设备，8 口面板；汇总栏显示端口 4/8、温度 29°C，端口标签与速率着色正常显示。

![28 口交换机面板](images/3.png)

图 3：28 口交换机双行端口布局，自动识别端口数量；汇总栏同时展示 CPU、内存、温度与风扇信息。

![端口悬浮提示与双向利用率](images/4.png)

图 4：48 口设备的端口悬浮提示。接口 `GigabitEthernet1/0/38` 显示类型 RJ45、状态“告警”、速率 1 Gbps、接收 0 bps、发送 976.5 Mbps、利用率 ↑97.65%，并展示“带宽利用率过高”告警及“告警持续 40 天 22 小时”。

## 安装步骤

### 方式一：整仓克隆（推荐）

```bash
# Zabbix 6.0 / 7.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/modules/

# Zabbix 7.4 / 8.0
git clone https://github.com/a786000980-jpg/zabbix_modules.git /usr/share/zabbix/ui/modules/
```

Zabbix 6.0 需要把本模块清单版本改为 1.0：

```bash
sed -i 's/"manifest_version": 2.0/"manifest_version": 1.0/' /usr/share/zabbix/modules/zabbix_switch_visual/manifest.json
```

### 方式二：单独部署模块

将 `zabbix_switch_visual` 目录复制到 Zabbix 前端模块目录（7.4/8.0 为 `/usr/share/zabbix/ui/modules/`，6.0/7.0 为 `/usr/share/zabbix/modules/`），然后执行：

```bash
cd /usr/share/zabbix/ui/modules/zabbix_switch_visual
bash install.sh
```

`install.sh` 以脚本所在目录为模块目录，也支持显式传参：`bash install.sh /path/to/zabbix_switch_visual`。脚本会创建 `data/`、设置 `www-data` 权限并清理 PHP opcache。

### 启用模块

1. Zabbix Web → **管理 → 模块**（Administration → Modules）。
2. 点击 **扫描目录**（Scan directory）。
3. 启用 **Switch Visual Panel**（中文界面显示为“交换机可视化面板”）。
4. 如组件对特定用户不可见，在 **管理 → 用户 → 前端模块** 中勾选该模块。

## 仪表盘组件配置

新增仪表盘组件并选择 “Switch Visual Panel” 后，主要配置项如下：

| 分组 | 配置项 | 默认值 | 说明 |
|---|---|---|---|
| 基础 | 主机群组 / 主机 | 空 | 主机为单选；单主机面板便于拖拽排序 |
| 端口 | 入/出带宽监控项模式 | `ifInOctets[*]` / `ifOutOctets[*]` | 自动检测时也兼容 `net.if.in[`、`ifHCInOctets[` 等常见前缀 |
| 端口 | 流量监控项单位为比特/秒 | 否 | 默认按字节/秒处理；勾选后不再乘 8 |
| 端口 | 状态 / 速率监控项模式 | `ifOperStatus[*]` / `ifHighSpeed[*]` | 用于端口在线状态与着色 |
| 端口 | 入/出错误包监控项模式 | `ifInErrors[*]` / `ifOutErrors[*]` | 仅“每秒变化”预处理的错误项参与染色 |
| 端口 | 错误包告警/故障阈值 | 1 / 10 个/秒 | 原始累计计数器只在悬浮提示显示累计值 |
| 端口 | 接口别名 / PoE 状态 / PoE 功率 / 双工 / SFP 光功率模式 | 空 | 可选，留空则不展示对应信息 |
| 外观 | 端口形状 / RJ45 端口数 / RJ45 位置 / SFP 端口数 | 金属 / 24 / 前面 / 0 | 自动识别开启时以识别结果为准 |
| 外观 | 端口行数 / 反转行序 / 顺序排列 | 2 行 / 否 / 否 | 华为设备常用“反转行序”；1–24/25–48 布局用“顺序排列” |
| 外观 | 缩放 / 端口别名 / 端口索引起始 | 100% / 空 / 1 | 面板出现内部滚动条时调小缩放（如 66%） |
| 系统 | 运行时间 / 序列号 / 型号 / CPU / 内存 / 温度 | 空 | 温度支持多个传感器，面板显示最大值 |
| 系统 | 温度告警阈值 / PoE 总功耗 / PoE 容量 / 风扇状态 / 风扇正常值 | 0（禁用）/ 空 / 空 / 空 / 3 | 风扇正常值依厂商 MIB 而定 |
| 显示 | 自动识别 / 汇总栏 / 排除端口 | 是 / 是 / 空 | 排除端口支持名称子串、纯数字索引与 `mgmt*` 通配符 |
| 显示 | 端口号 / 端口标签 / 迷你图窗口 / 利用率阈值 | 是 / 是 / 30 分钟 / 80% | 阈值仅影响提示，不改变告警本身 |

## 对监控模板的要求

- 接口监控项的名称或 `interface` 标签需包含接口名，例如 `接口 GigabitEthernet1/0/10: 入向流量`；标准 SNMP 模板通常已满足。
- 带宽监控项默认按字节/秒解析；若监控项输出 bits/sec，请勾选“流量监控项单位为比特/秒”。
- 错误包监控项若未配置“每秒变化”（ZBX_PREPROC_DELTA_SPEED = 10）预处理，则不参与阈值染色，避免累计计数器导致全端口误报。
- 端口告警来自 Zabbix 活动问题（problems），需保证触发器与接口名能正确匹配。
- `data/` 目录必须由前端运行用户可写，否则拖拽排序无法保存（`install.sh` 已处理）。

## 常见问题

| 现象 | 处理 |
|---|---|
| 面板显示“未找到端口” | 检查主机是否正确、监控项键值模式是否与模板实际 key 匹配 |
| 部分交换机不显示品牌标记或型号 | 1.8.26 起按最小 `itemid` 稳定读取 `system.objectid` / `system.hw.model`，`lastvalue` 为空时回退读取历史值；请确认模板存在对应监控项 |
| 1G 端口显示 7.5Gbps、利用率 800% | 检查“每秒变化 + ×8”预处理项的 `params` 字段识别；1.8.21 起已兼容 Zabbix 7.0 API |
| 12/28/36/44 口设备后半段 RJ45 被识别为 SFP | 1.8.20 起按标准机箱规格判定铜口数量 |
| 堆叠设备丢失端口 | 1.8.20 起接口名型 key 使用完整接口名作为身份 |
| 悬浮提示离线时长恒为 1 分钟 | 1.8.20 起改用状态翻转时间/告警开始时间；超保留期显示“≥ 30天” |
| 在线端口因带宽利用率告警被标红 | 1.8.22 起按告警严重性分级着色，2–3 级显示黄色 |
| 利用率显示 0% 但存在利用率告警 | 1.8.23 起双向显示 ↓接收% ↑发送% |
| 面板过高出现内部滚动条 | 在组件设置中调小缩放（如 66%），每面板独立一行并拖满宽度 |

## 目录结构

```
zabbix_switch_visual/
├── manifest.json               # 模块清单（版本 1.8.26）
├── Widget.php                  # 模块入口
├── install.sh                  # 一键部署脚本
├── README.md / README_en.md    # 使用文档
├── CHANGELOG.md                # 变更记录
├── DEPLOY.md                   # 部署与历史修复说明
├── actions/                    # 视图、迷你图、排序保存三个动作
├── includes/                   # 数据获取、表单、翻译
├── views/                      # 组件表单与渲染模板
└── assets/                     # 前端 JS 与图片资源
```

## 许可证

本模块采用 **GPL-2.0**，与上游 Zabbix 许可证条款一致。完整条款见仓库根目录 [LICENSE](../LICENSE)，Zabbix 官方说明见 https://www.zabbix.com/license 。分发时请保留原作者 [@X-Mars](https://github.com/X-Mars) 与上游 [Mauro Serafini](https://github.com/Mauro-Serafini/Zabbix-Switch-Visual-Widget) 的署名；本修改版由 [@a786000980-jpg](https://github.com/a786000980-jpg) 维护。
