#!/usr/bin/env bash
# ============================================================================
#  zabbix-no-slideshow-v2.sh  —  隐藏仪表盘"播放幻灯片"按钮 + 彻底禁用自动跳页
# ----------------------------------------------------------------------------
#  适用: 仅 Zabbix 8.0（LTS）；脚本内保留的 7.x 匹配分支未验证，不提供支持
#        前端路径自动探测, RHEL/CentOS/Rocky/Alma/Debian/Ubuntu 通用
#  用法:
#        sudo bash zabbix-no-slideshow-v2.sh        # 应用
#        sudo bash zabbix-no-slideshow-v2.sh -r     # 回滚(恢复备份)
#        sudo bash zabbix-no-slideshow-v2.sh -c     # 只检查状态,不改动
#  说明:
#    - 双保险方案: CSS隐藏按钮 + JS禁用自动播放 + 数据库改auto_start=0
#    - 备份文件后缀 .bak_noslide 保留在同目录, 升级 Zabbix 后重跑本脚本即可
#    - 升级后JS会被覆盖, 数据库里的 auto_start=0 仍然生效
# ============================================================================

BACKUP_SUF=".bak_noslide"
MARK_CSS="zabbix-no-slideshow"
MARK_JS="zabbix-no-slideshow"

# ---------- 探测前端根目录 ----------
find_ui_root() {
    local d
    for d in /usr/share/zabbix/ui /usr/share/zabbix /opt/zabbix/ui; do
        if [ -f "$d/js/class.dashboard.js" ]; then
            echo "$d"
            return 0
        fi
    done
    return 1
}

UI_ROOT="$(find_ui_root)"
if [ -z "$UI_ROOT" ]; then
    echo "[!] 未找到 Zabbix 前端目录(未发现 js/class.dashboard.js)。"
    echo "    请确认安装路径后, 在脚本顶部手动指定: UI_ROOT=/你的路径"
    exit 1
fi

JS="$UI_ROOT/js/class.dashboard.js"
STYLES="$UI_ROOT/assets/styles"
THEMES=(blue-theme.css dark-theme.css hc-light.css hc-dark.css blue-classic-theme.css dark-classic-theme.css)

[ "$(id -u)" -ne 0 ] && echo "[!] 需要 root 权限, 请用: sudo bash $0 $*" && exit 1

# ---------- 数据库密码自动探测 ----------
get_db_pass() {
    local conf="/etc/zabbix/web/zabbix.conf.php"
    if [ -f "$conf" ]; then
        grep "PASSWORD" "$conf" | cut -d"'" -f4
    fi
}

DB_PASS="$(get_db_pass)"

# ---------- 回滚 ----------
if [ "$1" = "-r" ]; then
    echo "== 回滚 =="
    if [ -f "$JS$BACKUP_SUF" ]; then
        mv "$JS$BACKUP_SUF" "$JS" && echo "[+] 已恢复 $JS"
    else
        echo "[-] JS备份不存在, 跳过"
    fi
    for t in "${THEMES[@]}"; do
        f="$STYLES/$t"
        if [ -f "$f$BACKUP_SUF" ]; then
            mv "$f$BACKUP_SUF" "$f" && echo "[+] 已恢复 $t"
        fi
    done
    echo ""
    echo "== 注意: 数据库里的 auto_start 不会自动恢复 =="
    echo "    如需恢复自动播放功能, 请手动在仪表盘设置里开启。"
    echo "完成。浏览器 Ctrl+F5 刷新页面查看效果。"
    exit 0
fi

# ---------- 只检查 ----------
if [ "$1" = "-c" ]; then
    echo "== 状态检查 (UI 根: $UI_ROOT) =="
    for t in "${THEMES[@]}"; do
        f="$STYLES/$t"
        if [ -f "$f" ]; then
            grep -q "$MARK_CSS" "$f" && echo "[已应用] 按钮隐藏: $t" || echo "[未应用] 按钮隐藏: $t"
        else
            echo "[不存在] $t (跳过)"
        fi
    done
    if grep -q "$MARK_JS" "$JS"; then
        echo "[已应用] JS自动播放禁用"
    else
        echo "[未应用] JS自动播放禁用 (升级后可能已被覆盖)"
    fi
    if [ -n "$DB_PASS" ]; then
        echo ""
        echo "== 数据库 auto_start 状态 =="
        mysql -uzabbix -p"$DB_PASS" zabbix -e "SELECT dashboardid, name, auto_start FROM dashboard WHERE auto_start=1;" 2>/dev/null
    fi
    exit 0
fi

# ---------- 1. 隐藏按钮 ----------
echo "== 1/3 隐藏'播放幻灯片'按钮 =="
found_theme=0
for t in "${THEMES[@]}"; do
    f="$STYLES/$t"
    [ -f "$f" ] || continue
    found_theme=1
    if grep -q "$MARK_CSS" "$f"; then
        echo "  [=] $t 已处理, 跳过"
    else
        [ -f "$f$BACKUP_SUF" ] || cp "$f" "$f$BACKUP_SUF"
        printf '\n/* %s: hide dashboard slideshow toggle button */\n.btn-dashboard-toggle-slideshow, .btn-dashboard-kioskmode-toggle-slideshow { display: none !important; }\n' "$MARK_CSS" >> "$f"
        echo "  [+] $t: 已追加隐藏规则"
    fi
done
[ "$found_theme" = 0 ] && echo "  [!] $STYLES 下未找到主题 CSS, 请检查"

# ---------- 2. JS层面禁用自动播放 ----------
echo ""
echo "== 2/3 JS层面禁用自动跳页 =="
if grep -q "$MARK_JS" "$JS"; then
    echo "  [=] 已处理, 跳过"
else
    [ -f "$JS$BACKUP_SUF" ] || cp "$JS" "$JS$BACKUP_SUF"
    changed=0

    # 7.x 写法1: auto_start === '1' (单引号字符串)
    for pat in "auto_start === '1'" "autoStart === '1'"; do
        if grep -qF "$pat" "$JS"; then
            sed -i "/$pat/s|if (|if (false \&\& /* $MARK_JS */ |" "$JS"
            echo "  [+] 匹配7.x写法: $pat"
            changed=1
        fi
    done

    # 8.0 写法: activate 方法里的 if (start_slideshow && ...)
    # 匹配 activate(start_slideshow = false) 函数体内的 start_slideshow 判断
    if grep -q "if (start_slideshow && this._dashboard_pages.size > 1)" "$JS"; then
        sed -i "/if (start_slideshow && this._dashboard_pages.size > 1)/s|if (|if (false \&\& /* $MARK_JS 8.0 */ |" "$JS"
        echo "  [+] 匹配8.0写法: activate(start_slideshow) 条件已禁用"
        changed=1
    fi

    if [ "$changed" = 1 ]; then
        if grep -q "false &&" "$JS"; then
            echo "  [+] class.dashboard.js: 自动播放条件已禁用"
        else
            echo "  [!] 已找到匹配行但替换未生效, 请手动检查: grep -n 'auto_start\\|start_slideshow' $JS"
        fi
    else
        echo "  [!] 未在 class.dashboard.js 中找到自动播放条件, 文件未改动。"
        echo "      请手动检查: grep -n 'auto_start\\|start_slideshow' $JS"
    fi
fi

# ---------- 3. 数据库层面禁用所有仪表盘自动启动 ----------
echo ""
echo "== 3/3 数据库层面: 关闭所有仪表盘自动启动 =="
if [ -z "$DB_PASS" ]; then
    echo "  [!] 未找到数据库密码, 跳过数据库修改"
    echo "      请手动执行: mysql -uzabbix -p zabbix -e \"UPDATE dashboard SET auto_start=0;\""
else
    before_count=$(mysql -uzabbix -p"$DB_PASS" zabbix -N -e "SELECT COUNT(*) FROM dashboard WHERE auto_start=1;" 2>/dev/null)
    mysql -uzabbix -p"$DB_PASS" zabbix -e "UPDATE dashboard SET auto_start=0;" 2>/dev/null
    after_count=$(mysql -uzabbix -p"$DB_PASS" zabbix -N -e "SELECT COUNT(*) FROM dashboard WHERE auto_start=1;" 2>/dev/null)
    echo "  [+] 修改前 auto_start=1 的仪表盘数量: $before_count"
    echo "  [+] 修改后 auto_start=1 的仪表盘数量: $after_count"
    echo "  [+] 已将所有仪表盘的自动启动幻灯片关闭"
fi

echo
echo "完成! 浏览器 Ctrl+F5 强制刷新页面即可生效(无需重启服务)。"
echo "如需恢复原样: sudo bash $0 -r"
echo ""
echo "注意: 数据库里的 auto_start 改成0后, 即使升级覆盖了JS文件, 也不会再自动轮播。"
