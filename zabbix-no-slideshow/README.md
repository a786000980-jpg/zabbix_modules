# Zabbix 禁用仪表盘幻灯片播放脚本（操作手册）

[返回仓库首页](../README.md)

本脚本用于关闭 Zabbix 仪表盘的“播放幻灯片 / 自动跳页”功能。它采用三层机制：

1. **CSS 层**：在前端主题样式中追加隐藏规则，隐藏“播放幻灯片”按钮；
2. **JS 层**：修改 `js/class.dashboard.js`，使自动播放判断条件恒为 `false`；
3. **数据库层**：将所有仪表盘的 `dashboard.auto_start` 置为 `0`，即使后续升级覆盖了 JS/CSS，自动轮播也不会重新生效。

> **适用版本：仅 Zabbix 8.0（LTS）**。脚本内保留的 7.x 匹配分支未经验证，不提供支持。6.x / 7.x 请勿使用。

## 环境要求

| 项目 | 要求 |
|---|---|
| Zabbix 版本 | 8.0（LTS），其他版本不支持 |
| 操作系统 | RHEL / CentOS / Rocky / Alma / Debian / Ubuntu 等常见发行版 |
| 权限 | root 或 sudo |
| 前端目录 | 自动探测 `/usr/share/zabbix/ui`、`/usr/share/zabbix`、`/opt/zabbix/ui`，以存在 `js/class.dashboard.js` 为准 |
| 数据库工具 | 需安装 `mysql` 命令行客户端 |
| 数据库密码 | 从 `/etc/zabbix/web/zabbix.conf.php` 的 `PASSWORD` 行读取；读取失败时跳过数据库修改 |

## 文件说明

```
zabbix-no-slideshow/
├── zabbix-no-slideshow-v2.sh   # 主脚本
└── README.md                   # 本操作手册
```

脚本默认原文件备份后缀为 `.bak_noslide`，与源文件存放在同一目录。

## 执行前准备

建议在变更前后保留退出路径：

```bash
# 备份前端目录（按实际安装路径调整）
sudo cp -a /usr/share/zabbix/ui /usr/share/zabbix/ui.bak_$(date +%F)

# 备份 Zabbix 数据库
mysqldump -uzabbix -p zabbix > zabbix_db_$(date +%F).sql
```

确认 `mysql` 客户端可用，且 `/etc/zabbix/web/zabbix.conf.php` 中可读取到数据库密码。若你的密码存放方式不同，脚本会跳过第 3 步数据库修改，此时需按提示手动执行。

## 操作命令

脚本可从任意目录执行，需 root 权限：

| 目的 | 命令 |
|---|---|
| 只检查状态，不改动任何文件 | `sudo bash zabbix-no-slideshow-v2.sh -c` |
| 应用禁用（默认） | `sudo bash zabbix-no-slideshow-v2.sh` |
| 回滚（恢复备份的 CSS/JS） | `sudo bash zabbix-no-slideshow-v2.sh -r` |

## 应用过程说明

执行默认命令后，脚本依次输出三个阶段：

1. **1/3 隐藏按钮**：遍历 `assets/styles/` 下的主题 CSS（`blue-theme.css`、`dark-theme.css`、`hc-light.css`、`hc-dark-theme.css`、`blue-classic-theme.css`、`dark-classic-theme.css`），追加带 `zabbix-no-slideshow` 标记的隐藏规则；已有标记则跳过。原文件备份为 `*.bak_noslide`。
2. **2/3 JS 禁用自动跳页**：备份 `js/class.dashboard.js` 后，将自动播放条件改为 `if (false && /* zabbix-no-slideshow ... */ ...)`。8.0 中匹配 `activate(start_slideshow)` 里的 `start_slideshow` 判断；7.x 的字符串判断分支仅为兼容保留，未验证。
3. **3/3 数据库禁用**：读取数据库密码后统计并修改 `auto_start=1` 的仪表盘数量，输出修改前后数量。

完成后在浏览器按 **Ctrl+F5** 强制刷新即可生效，无需重启 Zabbix 服务。

## 验证方法

```bash
# 1. 脚本状态检查：应显示“[已应用] 按钮隐藏”和“[已应用] JS自动播放禁用”
sudo bash zabbix-no-slideshow-v2.sh -c

# 2. 数据库检查：应无输出或仅显示 auto_start=0 的仪表盘
mysql -uzabbix -p zabbix -e "SELECT dashboardid, name, auto_start FROM dashboard WHERE auto_start=1;"

# 3. 前端检查：主题 CSS 中应出现标记
grep -n "zabbix-no-slideshow" /usr/share/zabbix/ui/assets/styles/blue-theme.css
```

页面层面：仪表盘右上角不再显示幻灯片播放按钮，仪表盘不再自动切换页面。

## 备份与回滚

- 回滚命令：`sudo bash zabbix-no-slideshow-v2.sh -r`。
- 回滚会恢复 `class.dashboard.js` 与各主题 CSS 的 `.bak_noslide` 备份文件。
- **回滚不会自动恢复数据库的 `auto_start` 值**。如需恢复自动播放，请在仪表盘设置中手动开启，或执行：

```bash
mysql -uzabbix -p zabbix -e "UPDATE dashboard SET auto_start=1 WHERE dashboardid=<仪表盘ID>;"
```

- Zabbix 升级后前端 JS/CSS 会被覆盖，按钮可能重新出现；重新运行一次本脚本即可。数据库中 `auto_start=0` 的设置不会因升级丢失，仍可阻止自动轮播。

## 注意事项与风险

- 本脚本直接修改 Zabbix 前端文件与数据库，生产环境请先备份并在测试环境验证。
- 仅支持 Zabbix 8.0；不要在 6.x / 7.x 环境使用。
- 脚本为幂等设计：检测到 `zabbix-no-slideshow` 标记时会跳过对应文件，不会重复追加规则。
- 主题 CSS 列表中的文件若不存在会跳过；若你的站点使用列表之外的自定义主题，需自行追加隐藏规则。
- 脚本隐藏的是播放入口并关闭自动启动，不会删除仪表盘页面或修改触发器配置。

## 故障排查

| 现象 | 原因与处理 |
|---|---|
| `[!] 未找到 Zabbix 前端目录` | 前端不在三个默认路径中。按提示在脚本顶部手动指定 `UI_ROOT=/你的路径`。 |
| `[!] 未找到数据库密码, 跳过数据库修改` | 检查 `/etc/zabbix/web/zabbix.conf.php` 是否存在且 `PASSWORD` 行格式可解析；或按提示手动执行 `UPDATE dashboard SET auto_start=0;`。 |
| `未在 class.dashboard.js 中找到自动播放条件` | 版本不匹配或前端被定制。用 `grep -n 'auto_start\|start_slideshow' $JS` 检查实际代码。 |
| 页面仍显示播放按钮 / 仍自动轮播 | 先执行 `Ctrl+F5` 清缓存；再运行 `-c` 检查标记；确认数据库 `auto_start` 已为 0；如使用 CDN 或反向代理缓存，同步清理。 |
| 升级后按钮重新出现 | 前端文件被升级包覆盖，重新运行脚本即可。 |
| 已回滚但仍不自动播放 | 数据库 `auto_start` 未恢复，按上文手动开启。 |

## 许可证

本脚本与仓库一同采用 **GPL-2.0**，完整条款见 [`../LICENSE`](../LICENSE)。
