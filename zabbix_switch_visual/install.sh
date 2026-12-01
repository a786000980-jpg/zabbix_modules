#!/bin/bash
# switch_visual 1.8.26 一键部署脚本
# 用法: bash install.sh [模块目录]
# 默认使用脚本所在目录，兼容独立 zip 部署与整仓 git clone 部署。

set -e

MODULE_DIR="${1:-$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)}"

echo "=== switch_visual 1.8.26 部署开始 ==="
echo "模块目录: $MODULE_DIR"

# 1. 校验目录（必须包含 manifest.json，避免误操作其它目录）
if [ ! -f "$MODULE_DIR/manifest.json" ]; then
    echo "错误: 未找到 $MODULE_DIR/manifest.json"
    echo "请先把模块目录放到 /usr/share/zabbix/ui/modules/ 或 /usr/share/zabbix/modules/ 下再执行。"
    exit 1
fi

# 2. 创建 data 目录（拖拽排序的持久化文件存放位置）
mkdir -p "$MODULE_DIR/data"

# 3. 设置权限（www-data 为 Debian/Ubuntu 下 Zabbix 前端运行用户）
echo "设置目录权限..."
chown -R www-data:www-data "$MODULE_DIR"
chmod -R 755 "$MODULE_DIR"
chmod -R 775 "$MODULE_DIR/data"

# 4. 清理 PHP opcache
echo "清理 PHP 缓存..."
php -r 'opcache_reset();' 2>/dev/null || true

echo ""
echo "=== 部署完成 ==="
echo "请在 Zabbix 后台 → 管理 → 模块 中启用 Switch Visual Panel。"
echo "拖拽排序功能已开启，data 目录权限已配置。"
