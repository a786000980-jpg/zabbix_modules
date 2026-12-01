<?php declare(strict_types=1);

$hosts       = $data['hosts']            ?? [];
$fields      = $data['fields']           ?? [];
// Stable per-instance class — prevents dynamic CSS rules (zoom, chassis color, bg) from bleeding across widgets
$widget_uid  = 'swi' . substr(md5(serialize($fields)), 0, 7);

// Persisted chassis drag order (data/order_<uid>.json, written by the
// widget.switchvisual.saveorder action). Loaded once here and applied to
// $hosts right before the render loop below.
$sw_order_map  = [];
$sw_order_file = dirname(__DIR__) . '/data/order_' . $widget_uid . '.json';
if (is_readable($sw_order_file)) {
    $sw_saved = json_decode((string) @file_get_contents($sw_order_file), true);
    if (is_array($sw_saved)) {
        $sw_i = 0;
        foreach ($sw_saved as $sw_nm) {
            if (is_string($sw_nm) && trim($sw_nm) !== '') {
                $sw_order_map[trim($sw_nm)] = $sw_i++;
            }
        }
    }
}
$no_host     = $data['no_host']          ?? false;
$error       = $data['error']            ?? null;
$widget_name = (string) ($data['widget_name'] ?? $data['name'] ?? 'Switch');
$scale           = max(0.4, min(3.0, (float) ($fields['scale'] ?? 100) / 100));
$port_rows       = max(1, min(2, (int) ($fields['port_rows']      ?? 2)));
$port_inverted   = (bool)(int)($fields['port_inverted']   ?? 0);
$port_sequential = (bool)(int)($fields['port_sequential'] ?? 0);
$port_shape      = (int)  ($fields['port_shape']          ?? 3);
if (!in_array($port_shape, [1, 2, 3], true)) $port_shape = 3;
$show_port_nums  = (bool)(int)($fields['show_port_numbers'] ?? 1);
$show_port_lbls  = (bool)(int)($fields['show_port_labels']  ?? 1);

// Module-local translator (EN → zh_CN when the user language is Chinese)
$t = static fn(string $s): string => \Modules\SwitchVisual\Includes\Translation::t($s);

$sfx = static function(string $state): string {
    return ['green' => 'g', 'amber' => 'a', 'red' => 'r', 'gray' => 'z', 'blue' => 'g'][$state] ?? 'z';
};

// Compact value formatter — bytes/sec from ifInOctets/ifOutOctets
$fmt_bw = static function(float $val): string {
    $b = abs($val) * 8;  // bytes/sec → bits/sec
    if ($b >= 1e9)  return round($b / 1e9, 2) . ' Gbps';
    if ($b >= 1e6)  return round($b / 1e6, 1) . ' Mbps';
    if ($b >= 1e3)  return round($b / 1e3, 0) . ' Kbps';
    return max(0, (int) $b) . ' bps';
};

// Duration formatter for "down for X" display
$fmt_dur = static function(int $secs) use ($t): string {
    if ($secs <= 0) return '';
    $d = (int) ($secs / 86400);
    $h = (int) (($secs % 86400) / 3600);
    $m = (int) (($secs % 3600) / 60);
    if ($d > 0) return $d . $t('d') . ($h > 0 ? ' ' . $h . $t('h') : '');
    if ($h > 0) return $h . $t('h') . ($m > 0 ? ' ' . $m . $t('m') : '');
    return max(1, $m) . $t('m');
};

// .sw-outer contains the dynamic zoom — defined separately below
$css = <<<'CSS'
.sw-chassis{
    border:1px solid #1a2028;border-radius:8px;padding:10px 14px 8px 14px;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.15),0 6px 20px rgba(0,0,0,.4);
    display:inline-flex;flex-direction:column;gap:8px;
}
.sw-hdr{display:flex;justify-content:space-between;align-items:baseline;gap:14px;
    padding-bottom:6px;border-bottom:1px solid rgba(255,255,255,.18);cursor:grab;user-select:none;}
.sw-hdr:active{cursor:grabbing;}
.sw-hdr-name{font-family:monospace;font-size:13px;font-weight:700;
    color:#e8f2fc;letter-spacing:.04em;}
.sw-hdr-left{display:flex;flex-direction:row;align-items:baseline;gap:10px;min-width:0;}
.sw-hdr-model{font-family:monospace;font-size:11px;font-weight:700;
    color:#7fb4e0;letter-spacing:.02em;opacity:.92;white-space:nowrap;}
.sw-hdr-ip{font-family:monospace;font-size:11px;color:#8aaec8;font-weight:600;}
.sw-port-area{display:flex;align-items:flex-start;gap:14px;}
.sw-rj-block{display:flex;flex-direction:column;gap:4px;}
.sw-sfp-block{display:flex;flex-direction:column;gap:4px;
    border-left:2px solid #3d4d5a;padding-left:12px;}
.sw-row{display:flex;flex-direction:row;gap:3px;align-items:flex-start;}
.sw-pw{display:flex;flex-direction:column;align-items:center;gap:2px;cursor:pointer;width:32px;overflow:hidden;}
.sw-p{width:18px;height:16px;border-radius:2px 2px 3px 3px;border:2px solid #2d3340;
    background:linear-gradient(180deg,#1c2230 0%,#0a0e16 20%,#050810 100%);
    display:flex;align-items:flex-end;justify-content:center;padding-bottom:2px;
    position:relative;
    box-shadow:inset 0 6px 10px rgba(0,0,0,.95),inset 2px 0 5px rgba(0,0,0,.55),
               inset -2px 0 5px rgba(0,0,0,.55),inset 0 -1px 1px rgba(255,255,255,.05),
               0 1px 0 rgba(255,255,255,.07);}
.sw-p::before{content:'';position:absolute;top:0;left:22%;right:22%;height:2px;
    background:linear-gradient(180deg,#2a3444 0%,#141c28 100%);border-radius:0 0 2px 2px;}
.sw-p-g{border-color:#1f9048;background:linear-gradient(180deg,#122a18 0%,#051008 20%,#020704 100%);}
.sw-p-a{border-color:#a07d00;background:linear-gradient(180deg,#201800 0%,#0c0900 20%,#060400 100%);}
.sw-p-r{border-color:#a02828;background:linear-gradient(180deg,#220a0a 0%,#0e0404 20%,#060202 100%);}
.sw-p-z{border-color:#364050;background:linear-gradient(180deg,#1c2030 0%,#0e1220 20%,#080c16 100%);}
.sw-led{width:10px;height:4px;border-radius:1px;background:#1c2030;}
.sw-led-g{background:#2ad468;box-shadow:0 0 6px rgba(39,192,96,.9),0 0 2px rgba(42,212,104,.6);animation:sw-pulse 1.4s ease-in-out infinite;}
.sw-led-a{background:#e89000;box-shadow:0 0 6px rgba(232,144,0,.9),0 0 2px rgba(224,128,0,.6);}
@keyframes sw-pulse{0%,100%{opacity:1}50%{opacity:.3}}
.sw-led-r{background:#e83838;box-shadow:0 0 6px rgba(232,56,56,.9),0 0 2px rgba(224,48,48,.6);animation:sw-pulse 1.4s ease-in-out infinite;}
.sw-led-z{background:#1c2030;}
.sw-sfp{width:26px;height:19px;border-radius:2px;border:2px solid #1a406a;
    background:linear-gradient(180deg,#0c1520 0%,#060d14 100%);
    display:flex;align-items:center;justify-content:center;position:relative;
    box-shadow:inset 0 2px 3px rgba(0,0,0,.5),inset 0 -1px 0 rgba(255,255,255,.04);}
.sw-sfp-g{border-color:#1f9048;background:linear-gradient(180deg,#071a0e 0%,#030e08 100%);}
.sw-sfp-a{border-color:#a07d00;background:linear-gradient(180deg,#130e00 0%,#0a0700 100%);}
.sw-sfp-r{border-color:#a02828;background:linear-gradient(180deg,#150404 0%,#0a0202 100%);}
.sw-sfp-z{border-color:#1a406a;background:linear-gradient(180deg,#0c1520 0%,#060d14 100%);}
.sw-sfp-dot{width:8px;height:8px;border-radius:50%;background:#1e3050;flex-shrink:0;}
.sw-sfp-dot-g{background:#2ad468;box-shadow:0 0 5px rgba(39,192,96,.9);animation:sw-pulse 1.4s ease-in-out infinite;}
.sw-sfp-dot-a{background:#e89000;box-shadow:0 0 5px rgba(232,144,0,.9);}
.sw-sfp-dot-r{background:#e83838;box-shadow:0 0 5px rgba(232,56,56,.9);animation:sw-pulse 1.4s ease-in-out infinite;}
.sw-sfp-dot-z{background:#1e3050;}
.sw-num{font-size:9px;font-family:monospace;font-weight:700;line-height:1;}
.sw-num-g{color:#30c870;}.sw-num-a{color:#d09000;}.sw-num-r{color:#c03030;}.sw-num-z{color:#5a7090;}
.sw-alias{font-size:7px;font-family:monospace;color:#c8e0f4;line-height:1;font-weight:700;
    min-height:7px;width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center;}
.sw-sum{border-top:1px solid rgba(255,255,255,.12);padding-top:6px;
    display:flex;flex-wrap:wrap;gap:0;font-family:monospace;}
.sw-sum-k{font-size:10px;color:#6888a0;font-weight:600;}
.sw-sum-v{font-size:10px;color:#b0ccdf;font-weight:700;margin-right:12px;}
.sw-sum-alert{color:#ff4444;text-decoration:underline;animation:sw-pulse 1.4s ease-in-out infinite;}
.sw-empty{padding:18px 24px;font-size:12px;font-family:monospace;color:#c8d8e8;
    text-align:center;background:rgba(255,255,255,.07);border-radius:4px;}
.sw-err{color:#ff6060;font-weight:bold;}
.sw-warn{color:#ffd060;font-weight:bold;}
.sw-ub{height:4px;width:18px;background:#141c28;border-radius:1px;overflow:hidden;display:block;}
.sw-ubr{display:block;height:2px;background:#27c060;}
.sw-ubt{display:block;height:2px;background:#4499ff;}
.sw-ubw0{width:0;}.sw-ubw1{width:10%;}.sw-ubw2{width:20%;}.sw-ubw3{width:30%;}
.sw-ubw4{width:40%;}.sw-ubw5{width:50%;}.sw-ubw6{width:60%;}.sw-ubw7{width:70%;}
.sw-ubw8{width:80%;}.sw-ubw9{width:90%;}.sw-ubw10{width:100%;}
.sw-poe::after{content:'';position:absolute;top:1px;right:1px;width:3px;height:3px;border-radius:50%;background:#ffcc00;box-shadow:0 0 4px rgba(255,204,0,.9);}
/* Shape ports: the 1px corner is clipped away — keep the PoE dot inside the wide body step */
.sw-shape.sw-poe::after{top:26%;right:10%;}
.sw-hdx{border-style:dashed!important;}
/* Speed-tier overrides — only affect green (up) ports */
.sw-spd-100m.sw-p-g{border-color:#3a7020;background:linear-gradient(180deg,#0e2008 0%,#060c03 20%,#030601 100%);}
.sw-spd-100m .sw-led-g{background:#7ab848;box-shadow:0 0 4px rgba(100,168,56,.7);}
.sw-spd-100m.sw-sfp-g{border-color:#3a7020;background:linear-gradient(180deg,#0b1a05 0%,#060e03 100%);}
.sw-spd-100m .sw-sfp-dot-g{background:#7ab848;box-shadow:0 0 4px rgba(100,168,56,.7);}
.sw-spd-10g.sw-p-g{border-color:#00c890;background:linear-gradient(180deg,#002c22 0%,#000e0c 20%,#000806 100%);}
.sw-spd-10g .sw-led-g{background:#00f0b0;box-shadow:0 0 9px rgba(0,230,170,1),0 0 3px rgba(0,255,200,.7);}
.sw-spd-10g.sw-sfp-g{border-color:#00c890;background:linear-gradient(180deg,#001f18 0%,#000e0c 100%);}
.sw-spd-10g .sw-sfp-dot-g{background:#00f0b0;box-shadow:0 0 9px rgba(0,230,170,1);}
.sw-warn-icon{font-size:11px;color:#ffcc00;font-weight:700;cursor:pointer;
    padding:1px 6px;border-radius:3px;background:rgba(255,200,0,.18);flex-shrink:0;}
/* Global aggregate sparkline */
.sw-gspk-wrap{padding:3px 0 1px;border-top:1px solid rgba(255,255,255,.08);position:relative;}
.sw-gspk{width:100%;height:22px;background-size:100% 100%;background-repeat:no-repeat;
    border-radius:2px;}
.sw-gspk-legend{position:absolute;top:4px;right:5px;display:flex;gap:8px;font-size:9px;
    line-height:1;pointer-events:none;text-shadow:0 0 4px #000;}
/* ── Port shape styles 1 & 2 (stepped / metal — aiops design; style 3 = classic above) ── */
.sw-slot{height:32px;display:flex;align-items:flex-end;justify-content:center;}
.sw-shape{position:relative;flex-shrink:0;}
.sw-shape-rj{width:32px;height:32px;}
.sw-shape-sfp{width:34px;height:28px;}
/* Clipped body — state fills / metal inner live inside; LED triangles stay unclipped on the root */
.sw-body{position:absolute;inset:0;}
.sw-body-rj{clip-path:polygon(70% 0%,70% 9.4%,80% 9.4%,80% 21.9%,100% 21.9%,100% 100%,0% 100%,0% 21.9%,20% 21.9%,20% 9.4%,30% 9.4%,30% 0%);}
.sw-body-rj.sw-down{clip-path:polygon(70% 100%,70% 90.6%,80% 90.6%,80% 78.1%,100% 78.1%,100% 0%,0% 0%,0% 78.1%,20% 78.1%,20% 90.6%,30% 90.6%,30% 100%);}
.sw-body-sfp{clip-path:polygon(70% 0%,70% 10.7%,100% 10.7%,100% 100%,0% 100%,0% 10.7%,30% 10.7%,30% 0%);}
.sw-body-sfp.sw-down{clip-path:polygon(70% 100%,70% 89.3%,100% 89.3%,100% 0%,0% 0%,0% 89.3%,30% 89.3%,30% 100%);}
/* solid state fills (style 1 + LED triangles) — overridden per widget by the color fields */
.sw-c-g{background:#2ad468;}
.sw-c-a{background:#e89000;}
.sw-c-r{background:#e83838;}
.sw-c-z{background:#1f2730;}
.sw-spd-100m.sw-c-g{background:#c8a020;}
.sw-spd-10g.sw-c-g{background:#2090e0;}
/* style 2: metal body + state-colored socket (+ 8 gold pins on RJ45) */
.sw-s2 .sw-s2-in{position:absolute;inset:0;
    background:linear-gradient(180deg,#e3e8ec 0%,#aab4bd 22%,#7e8a94 48%,#b9c2ca 75%,#6d7883 100%);}
.sw-s2.sw-down .sw-s2-in{transform:scaleY(-1);}
.sw-s2-hl{position:absolute;left:0;right:0;top:0;height:46%;
    background:linear-gradient(180deg,rgba(255,255,255,.45),rgba(255,255,255,0));}
.sw-s2-socket{position:absolute;left:10%;right:10%;top:25%;height:70%;border-radius:1px;
    background:linear-gradient(180deg,#05070a 0%,#141920 55%,#05070a 100%);
    box-shadow:inset 0 0 2px rgba(0,0,0,.9);}
/* socket filled with the port state color (like style 1 bodies) — base defaults,
   overridden per widget by the configured color fields */
.sw-s2 .sw-s2-socket.sw-c-g{background:#2ad468;}
.sw-s2 .sw-s2-socket.sw-c-a{background:#e89000;}
.sw-s2 .sw-s2-socket.sw-c-r{background:#e83838;}
.sw-s2 .sw-s2-socket.sw-c-z{background:#1f2730;}
.sw-s2 .sw-s2-socket.sw-spd-100m.sw-c-g{background:#c8a020;}
.sw-s2 .sw-s2-socket.sw-spd-10g.sw-c-g{background:#2090e0;}
.sw-s2-pin{position:absolute;top:78%;width:1px;height:14%;
    background:linear-gradient(180deg,#e2c069,#8a6a24);}
/* LED triangles: left up-tri = own status (always rendered); right down-tri = paired bottom port (top row of 2-row layout only) */
.sw-tri{position:absolute;width:9px;height:8px;top:-4px;opacity:.3;}
.sw-tri-sfp{top:-8px;}
.sw-tri-up{left:-3px;clip-path:polygon(50% 0,100% 100%,0 100%);}
.sw-tri-down{right:-2px;clip-path:polygon(50% 100%,100% 0,0 0);}
.sw-tri-lit{opacity:1;}
.sw-tri-lit.sw-c-g,.sw-tri-lit.sw-c-r{animation:sw-pulse 1.4s ease-in-out infinite;}
/* ── Stack members: one labelled panel per member (auto-detect, multi-member) ── */
.sw-stacked{flex-direction:column;gap:12px;}
.sw-member-sec{display:flex;flex-direction:column;gap:5px;}
.sw-member-hdr{display:flex;align-items:baseline;gap:10px;font-family:monospace;}
.sw-member-name{font-size:11px;font-weight:700;color:#e8f2fc;letter-spacing:.04em;}
.sw-member-stats{font-size:9px;color:#8aaec8;font-weight:600;}
.sw-port-area{flex-wrap:wrap;}
/* Vendor tag in the chassis header */
.sw-vendor{font-size:10px;color:#a8c4dc;font-weight:700;padding:1px 8px 1px 7px;
    background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.15);
    border-radius:20px;white-space:nowrap;letter-spacing:.2px;display:inline-flex;
    align-items:center;}
.sw-vendor .dot{width:6px;height:6px;border-radius:50%;margin-right:6px;background:#54b0ff;}
/* Summary chip bar */
.sw-sumbar{display:flex;flex-wrap:wrap;gap:6px;padding:10px 12px 11px;
    background:linear-gradient(180deg,rgba(255,255,255,.05),rgba(0,0,0,.17));
    border-bottom:1px solid rgba(255,255,255,.12);}
.sw-chip{display:flex;align-items:center;gap:7px;padding:5px 10px 5px 8px;
    background:rgba(0,0,0,.26);border:1px solid rgba(255,255,255,.1);border-radius:8px;min-width:0;}
.sw-chip svg.ic{width:15px;height:15px;flex:none;opacity:.95;}
.sw-chip .txt{display:flex;flex-direction:column;line-height:1.15;min-width:0;}
.sw-chip .lb{font-size:8.5px;color:#8aa4bc;letter-spacing:.6px;text-transform:uppercase;white-space:nowrap;}
.sw-chip .vl{font-size:11.5px;color:#e8f2fc;font-weight:700;white-space:nowrap;font-variant-numeric:tabular-nums;}
.sw-chip.good svg.ic{color:#2ad468;}
.sw-chip.warn{border-color:rgba(232,144,0,.55);background:rgba(232,144,0,.12);}
.sw-chip.warn svg.ic,.sw-chip.warn .vl{color:#ffb028;}
.sw-chip.bad{border-color:rgba(232,56,56,.6);background:rgba(232,56,56,.13);}
.sw-chip.bad svg.ic,.sw-chip.bad .vl{color:#ff6060;}
/* Chassis frame: data ports left, management ports right */
.sw-frame{display:flex;flex-direction:row;align-items:flex-start;gap:12px;flex-wrap:nowrap;}
.sw-frame>.sw-port-area{flex:1 1 auto;min-width:0;}
/* Management port block — right-hand column */
.sw-mgmt-side{flex:0 0 auto;display:flex;flex-direction:column;gap:10px;min-width:0;}
.sw-mgmt-block{flex:0 0 auto;min-width:0;border-left:1px dashed rgba(255,255,255,.18);padding-left:12px;}
.sw-mgmt-row{display:flex;flex-direction:column;gap:6px;align-items:flex-start;}
.sw-mgmt-tag{font-size:9px;color:#8aa4bc;font-weight:700;letter-spacing:.8px;text-transform:uppercase;padding-top:2px;}
/* ── Sangfor / security-appliance panel (vendor = 深信服) — pure CSS faceplate ── */
/* Brushed-metal chassis: layered lighting + fine grain over the purple gradient */
.sw-sangfor{position:relative;display:flex;align-items:center;gap:18px;
    padding:16px 22px;border-radius:6px;overflow:hidden;line-height:1;
    background:
        radial-gradient(130% 110% at 10% 0%,rgba(255,255,255,.10),rgba(255,255,255,0) 52%),
        repeating-linear-gradient(90deg,rgba(255,255,255,.015) 0 1px,rgba(0,0,0,.015) 1px 2px),
        linear-gradient(165deg,#544889 0%,#483d7a 26%,#3d3368 62%,#332b58 100%);
    border:1px solid #14182a;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.22),inset 0 -1px 0 rgba(0,0,0,.5),
               inset 1px 0 0 rgba(255,255,255,.05),inset -1px 0 0 rgba(0,0,0,.3),
               0 2px 6px rgba(0,0,0,.45),0 8px 22px rgba(0,0,0,.45);}
/* Glass sheen across the upper half — reads as the faceplate's lacquered finish */
.sw-sangfor::before{content:'';position:absolute;top:0;left:0;right:0;height:46%;
    background:linear-gradient(180deg,rgba(255,255,255,.07),rgba(255,255,255,0));
    pointer-events:none;}
/* Lower-lip shading — separates the faceplate from the chassis body below */
.sw-sangfor::after{content:'';position:absolute;left:0;right:0;bottom:0;height:7px;
    background:linear-gradient(180deg,rgba(0,0,0,0),rgba(0,0,0,.30));pointer-events:none;}
/* Corner mounting screws (decoration only, never interactive) */
.sw-sf-screw{position:absolute;width:7px;height:7px;border-radius:50%;pointer-events:none;
    background:radial-gradient(circle at 35% 30%,#8a90a8 0%,#4a5068 55%,#181c2a 100%);
    box-shadow:inset 0 -1px 1px rgba(0,0,0,.7),inset 0 1px 1px rgba(255,255,255,.35),
               0 1px 1px rgba(0,0,0,.4);}
.sw-sf-screw::before{content:'';position:absolute;left:1px;right:1px;top:3px;height:1px;
    background:rgba(10,12,20,.85);transform:rotate(var(--sa,-40deg));}
.sw-sf-screw.tl{top:5px;left:5px;--sa:-40deg;}
.sw-sf-screw.tr{top:5px;right:5px;--sa:25deg;}
.sw-sf-screw.bl{bottom:5px;left:5px;--sa:60deg;}
.sw-sf-screw.br{bottom:5px;right:5px;--sa:-15deg;}
/* Brand column: logo lockup + model tag */
.sw-sf-brand{display:flex;flex-direction:column;align-items:center;gap:8px;flex-shrink:0;}
.sw-sf-lockup{display:flex;flex-direction:column;align-items:center;gap:2px;}
.sw-sf-lockup img{width:60px;height:60px;object-fit:contain;flex-shrink:0;
    filter:drop-shadow(0 1px 2px rgba(0,0,0,.5));}
.sw-sf-lockup span{font-family:Arial,Helvetica,sans-serif;font-size:22px;font-weight:800;
    color:#ffffff;letter-spacing:1px;text-shadow:0 1px 1px rgba(0,0,0,.5);}
.sw-sf-model{font-family:monospace;font-size:10px;font-weight:700;color:#cdd3ea;
    letter-spacing:2px;text-transform:uppercase;line-height:1;padding:2px 7px 3px;
    border:1px solid rgba(255,255,255,.22);border-radius:3px;background:rgba(0,0,0,.18);
    box-shadow:inset 0 1px 0 rgba(255,255,255,.08);}
/* Thin metal seam between the brand block and the port bay */
.sw-sf-div{flex:0 0 1px;align-self:stretch;margin:4px 0;box-shadow:1px 0 0 rgba(0,0,0,.28);
    background:linear-gradient(180deg,rgba(255,255,255,0),rgba(255,255,255,.30) 28%,
               rgba(255,255,255,.30) 72%,rgba(255,255,255,0));}
/* Recessed port bay — dark insert that frames the jacks (jack style untouched) */
.sw-sf-row{display:flex;flex-direction:row;gap:14px;align-items:flex-end;flex:1;
    padding:10px 16px 9px;border-radius:5px;
    background:linear-gradient(180deg,rgba(8,10,18,.34),rgba(8,10,18,.18));
    box-shadow:inset 0 2px 6px rgba(0,0,0,.55),inset 0 0 0 1px rgba(0,0,0,.35),
               inset 0 -1px 0 rgba(255,255,255,.06);}
/* Sangfor port bay must not stretch across the whole widget — keep it at
   natural content width so it aligns with the QiAnXin panel above. */
.sw-sangfor{width:max-content;max-width:100%;}
.sw-sangfor .sw-sf-row{flex:0 1 auto;gap:8px;}
.sw-sundray{width:max-content;max-width:100%;}
.sw-sundray .sw-sd-bay{flex:0 1 auto;gap:8px;}
/* Port cells reuse the switch layout's style-2 RJ45 (metal shell + gold pins +
   status triangle + RX/TX bar) via the global .sw-shape/.sw-s2/.sw-tri/.sw-c-*
   classes — only these panel-scoped tweaks are added here */
.sw-sf-port{display:flex;flex-direction:column;align-items:center;gap:5px;cursor:pointer;width:36px;}
/* the jack itself blinks on up/error — Sangfor panel only; the switch layouts'
   global .sw-tri rules are untouched (this panel renders no triangles).
   Smooth breathe like the switch LEDs, but via brightness instead of opacity:
   the dim phase keeps the state hue instead of graying against the metal,
   and per-widget custom colors keep working */
@keyframes sw-sf-blink{0%,100%{filter:brightness(1)}50%{filter:brightness(.42)}}
.sw-sangfor .sw-s2-socket.sw-c-g,.sw-sangfor .sw-s2-socket.sw-c-r{animation:sw-sf-blink 1.4s ease-in-out infinite;}
.sw-sangfor .sw-ub{width:32px;}
.sw-sf-port:hover .sw-shape::after{content:'';position:absolute;inset:-2px;
    border:1px solid rgba(255,215,94,.6);border-radius:4px;pointer-events:none;}
.sw-sf-label{font-family:monospace;font-size:11px;font-weight:700;color:#c8d8e8;line-height:1;text-align:center;}
/* state-colored labels — doubled class beats the .sw-sf-label base above;
   per-widget custom colors (.sw-outer.$uid .sw-num-*) still outrank these.
   Brightened vs the switch layout's #30c870/#5a7090 for contrast on the dark bay */
.sw-sf-label.sw-num-g{color:#3ee07e;}
.sw-sf-label.sw-num-a{color:#e8a020;}
.sw-sf-label.sw-num-r{color:#ff5050;}
.sw-sf-label.sw-num-z{color:#9aa8be;}
.sw-sf-slot{flex-shrink:0;width:110px;height:78px;border-radius:6px;
    background:linear-gradient(180deg,#2a3548 0%,#1a2236 100%);
    border:1px solid #141a2a;display:flex;flex-direction:column;
    align-items:center;justify-content:center;gap:8px;}
.sw-sf-slot-t{font-family:monospace;font-size:14px;font-weight:700;color:#b0c0d8;letter-spacing:1px;}
.sw-sf-slot-dots{display:flex;gap:5px;}
.sw-sf-slot-dot{width:12px;height:6px;border-radius:1px;background:#0c1220;border:1px solid #2a3548;}
/* ── Sundray / 信锐 AC panel (vendor = 信锐) — pure CSS faceplate ── */
/* Royal-blue chassis with the matte black upper band of the NAC hardware */
.sw-sundray{position:relative;display:flex;align-items:center;gap:16px;
    padding:16px 20px;border-radius:6px;overflow:hidden;line-height:1;
    background:
        radial-gradient(130% 120% at 8% 0%,rgba(255,255,255,.12),rgba(255,255,255,0) 55%),
        repeating-linear-gradient(90deg,rgba(255,255,255,.012) 0 1px,rgba(0,0,0,.012) 1px 2px),
        linear-gradient(170deg,#3560c6 0%,#2b4fae 42%,#24439a 70%,#1c3584 100%);
    border:1px solid #10182c;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.25),inset 0 -1px 0 rgba(0,0,0,.5),
               0 2px 6px rgba(0,0,0,.45),0 8px 22px rgba(0,0,0,.45);}
/* matte black upper band — the NAC chassis' dark top half */
.sw-sundray::before{content:'';position:absolute;top:0;left:0;right:0;height:40%;
    background:linear-gradient(180deg,#26262e 0%,#191920 55%,#101017 100%);
    box-shadow:inset 0 -1px 0 rgba(0,0,0,.65),inset 0 1px 0 rgba(255,255,255,.07);
    pointer-events:none;}
/* glass sheen on the blue lower half */
.sw-sundray::after{content:'';position:absolute;left:0;right:0;bottom:0;height:52%;
    background:linear-gradient(180deg,rgba(255,255,255,.05),rgba(255,255,255,0));
    pointer-events:none;}
/* brand column: diamond pinwheel roundel + SUNDRAY wordmark, model tag */
.sw-sd-brand{position:relative;z-index:1;display:flex;flex-direction:column;
    align-items:center;gap:10px;align-self:center;flex-shrink:0;padding:2px 0;}
.sw-sd-lockup{display:flex;flex-direction:column;align-items:center;gap:2px;}
/* SUNDRAY roundel — white diamond badge + four-hook pinwheel (official mark) */
.sw-sd-mark{width:40px;height:40px;flex-shrink:0;position:relative;transform:rotate(45deg);
    border-radius:5px;background:linear-gradient(180deg,#ffffff 0%,#eef1f7 100%);
    box-shadow:0 1px 3px rgba(0,0,0,.55),inset 0 1px 0 rgba(255,255,255,.9);}
.sw-sd-mark::before{content:'';position:absolute;inset:14%;border-radius:3px;
    background:conic-gradient(#2f6fd6 0 90deg,#f0a32b 90deg 180deg,
                              #2fa551 180deg 270deg,#e2453a 270deg 360deg);}
.sw-sd-mark::after{content:'';position:absolute;inset:31%;
    background:
        radial-gradient(circle,#f2f5fa 0 28%,rgba(242,245,250,0) 29%),
        linear-gradient(0deg,#f2f5fa 0 13%,rgba(242,245,250,0) 13% 87%,#f2f5fa 87% 100%),
        linear-gradient(90deg,#f2f5fa 0 13%,rgba(242,245,250,0) 13% 87%,#f2f5fa 87% 100%);}
.sw-sd-word{font-family:Arial,Helvetica,sans-serif;font-size:21px;font-weight:800;
    color:#ffffff;letter-spacing:1.5px;text-shadow:0 1px 1px rgba(0,0,0,.6);}
/* model tag: green diagonal stripe + skewed dark plate — inline with the
   wordmark on the black band, like the NAC-6020 hardware */
.sw-sd-tag{display:inline-flex;align-items:center;margin-left:6px;}
.sw-sd-tag .stripe{width:13px;height:20px;transform:skewX(-18deg);
    background:linear-gradient(105deg,#46c65a 0%,#2f9e44 100%);
    border-radius:1px;box-shadow:0 1px 2px rgba(0,0,0,.4);}
.sw-sd-tag .plate{margin-left:-3px;padding:3px 10px 4px;transform:skewX(-18deg);
    background:linear-gradient(180deg,#101527 0%,#0a0e1c 100%);border-radius:2px;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 1px 3px rgba(0,0,0,.5);}
.sw-sd-tag .plate .txt{display:block;transform:skewX(18deg);
    font-family:monospace;font-size:11px;font-weight:700;color:#eef4ff;letter-spacing:1px;}
/* recessed port bay on the blue half */
.sw-sd-bay{position:relative;z-index:1;display:flex;flex-direction:row;gap:12px;
    align-items:flex-end;flex:1;min-width:0;padding:12px 14px 9px;border-radius:5px;
    background:linear-gradient(180deg,rgba(4,8,20,.38),rgba(4,8,20,.16));
    box-shadow:inset 0 2px 8px rgba(0,0,0,.5),inset 0 0 0 1px rgba(0,0,0,.35),
               inset 0 -1px 0 rgba(255,255,255,.08);}
/* right-hand vent grille — diagonal louvres like the hardware */
.sw-sd-vent{position:relative;z-index:1;flex:0 0 104px;align-self:stretch;border-radius:6px;
    background:repeating-linear-gradient(112deg,#05070d 0 4px,#20293a 4px 6px,#0a0f18 6px 11px);
    box-shadow:inset 0 2px 10px rgba(0,0,0,.85),inset 0 0 0 1px rgba(0,0,0,.55),
               inset 0 1px 0 rgba(255,255,255,.06);}
.sw-sd-vent::after{content:'';position:absolute;inset:4px;border-radius:4px;
    box-shadow:inset 0 0 0 1px rgba(255,255,255,.05);pointer-events:none;}
/* jack blink + util bar width, scoped to this panel (mirrors the Sangfor one) */
.sw-sundray .sw-s2-socket.sw-c-g,.sw-sundray .sw-s2-socket.sw-c-r{animation:sw-sf-blink 1.4s ease-in-out infinite;}
.sw-sundray .sw-ub{width:32px;}
/* the metal seam must clear the matte black band (positioned ::before paints above static children) */
.sw-sundray .sw-sf-div{position:relative;z-index:1;}
/* ── Qianxin / 奇安信 NGFW panel (vendor = 奇安信) — pure CSS faceplate ── */
/* Deep-blue chassis like the NGIPS/NGFW hardware, official tiger-tally logo */
.sw-qianxin{position:relative;display:flex;align-items:center;gap:16px;
    padding:16px 20px;border-radius:6px;overflow:hidden;line-height:1;
    background:
        radial-gradient(130% 120% at 8% 0%,rgba(255,255,255,.12),rgba(255,255,255,0) 55%),
        repeating-linear-gradient(90deg,rgba(255,255,255,.012) 0 1px,rgba(0,0,0,.012) 1px 2px),
        linear-gradient(140deg,#234a82 0%,#16305c 45%,#0c1f3e 100%);
    border:1px solid #0a1424;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.18),inset 0 -1px 0 rgba(0,0,0,.5),
               0 2px 6px rgba(0,0,0,.45),0 8px 22px rgba(0,0,0,.45);}
/* light accent line across the top edge */
.sw-qianxin::before{content:'';position:absolute;top:0;left:0;right:0;height:2px;
    background:linear-gradient(90deg,rgba(77,166,255,.9),rgba(77,166,255,0));pointer-events:none;}
/* lower-lip shading */
.sw-qianxin::after{content:'';position:absolute;left:0;right:0;bottom:0;height:7px;
    background:linear-gradient(180deg,rgba(0,0,0,0),rgba(0,0,0,.30));pointer-events:none;}
/* brand column: tiger-tally logo block + QIANXIN lockup + model tag */
.sw-qx-brand{position:relative;z-index:1;display:flex;flex-direction:column;align-items:center;gap:4px;flex-shrink:0;padding:2px 0;}
.sw-qx-logo{width:118px;height:74px;border-radius:12px;
    background:radial-gradient(circle at 30% 25%,#1e4a8f,#0c2450 75%);
    box-shadow:inset 0 2px 8px rgba(255,255,255,.16),inset 0 -8px 16px rgba(0,0,0,.55),0 4px 14px rgba(0,0,0,.45);
    display:flex;align-items:center;justify-content:center;position:relative;}
.sw-qx-logo svg{display:block;}
.sw-qx-name{font-family:Arial,Helvetica,sans-serif;font-size:19px;font-weight:800;color:#eef6ff;letter-spacing:1px;text-shadow:0 1px 1px rgba(0,0,0,.5);}
.sw-qx-sub{font-family:monospace;font-size:8.5px;color:#9db8d8;letter-spacing:3px;font-weight:700;}
.sw-qx-tag{font-family:monospace;font-size:9.5px;font-weight:700;color:#cfe3f7;
    background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.18);
    padding:3px 10px;border-radius:14px;letter-spacing:.3px;white-space:nowrap;}
/* jack blink + util bar width scoped to this panel (mirrors Sangfor/Sundray) */
.sw-qianxin .sw-s2-socket.sw-c-g,.sw-qianxin .sw-s2-socket.sw-c-r{animation:sw-sf-blink 1.4s ease-in-out infinite;}
.sw-qianxin .sw-ub{width:32px;}
.sw-qianxin .sw-sf-div{position:relative;z-index:1;}
.sw-qianxin .sw-sf-row{background:linear-gradient(180deg,rgba(4,8,20,.38),rgba(4,8,20,.16));}
CSS;

// Helper: derive scoped port-color CSS from a 6-char hex + tier identifier.
// Tiers: '' = 1 Gbps base, '100m', '10g', 'alert', 'error'.
$port_color_css = static function(string $hex, string $tier, string $uid): string {
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $brd = sprintf('%02x%02x%02x', (int)($r * .65), (int)($g * .65), (int)($b * .65));
    $bh  = sprintf('%02x%02x%02x', (int)($r * .18), (int)($g * .18), (int)($b * .18));
    $bm  = sprintf('%02x%02x%02x', (int)($r * .08), (int)($g * .08), (int)($b * .08));
    $bl  = sprintf('%02x%02x%02x', (int)($r * .04), (int)($g * .04), (int)($b * .04));
    $nc  = sprintf('%02x%02x%02x', (int)($r * .70), (int)($g * .70), (int)($b * .70));
    $u   = ".sw-outer.{$uid} ";
    $css = '';
    switch ($tier) {
        case '': // 1 Gbps — override the base green classes
            $css .= "{$u}.sw-p-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 20%,#{$bl} 100%);}";
            $css .= "{$u}.sw-led-g{background:#{$hex};box-shadow:0 0 6px rgba({$r},{$g},{$b},.9),0 0 2px rgba({$r},{$g},{$b},.6);}";
            $css .= "{$u}.sw-sfp-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 100%);}";
            $css .= "{$u}.sw-sfp-dot-g{background:#{$hex};box-shadow:0 0 5px rgba({$r},{$g},{$b},.9);}";
            $css .= "{$u}.sw-num-g{color:#{$nc};}";
            break;
        case '100m':
            $css .= "{$u}.sw-spd-100m.sw-p-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 20%,#{$bl} 100%);}";
            $css .= "{$u}.sw-spd-100m .sw-led-g{background:#{$hex};box-shadow:0 0 4px rgba({$r},{$g},{$b},.7);}";
            $css .= "{$u}.sw-spd-100m.sw-sfp-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 100%);}";
            $css .= "{$u}.sw-spd-100m .sw-sfp-dot-g{background:#{$hex};box-shadow:0 0 4px rgba({$r},{$g},{$b},.7);}";
            break;
        case '10g':
            $css .= "{$u}.sw-spd-10g.sw-p-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 20%,#{$bl} 100%);}";
            $css .= "{$u}.sw-spd-10g .sw-led-g{background:#{$hex};box-shadow:0 0 9px rgba({$r},{$g},{$b},1),0 0 3px rgba({$r},{$g},{$b},.7);}";
            $css .= "{$u}.sw-spd-10g.sw-sfp-g{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 100%);}";
            $css .= "{$u}.sw-spd-10g .sw-sfp-dot-g{background:#{$hex};box-shadow:0 0 9px rgba({$r},{$g},{$b},1);}";
            break;
        case 'alert':
            $css .= "{$u}.sw-p-a{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 20%,#{$bl} 100%);}";
            $css .= "{$u}.sw-led-a{background:#{$hex};box-shadow:0 0 6px rgba({$r},{$g},{$b},.9),0 0 2px rgba({$r},{$g},{$b},.6);}";
            $css .= "{$u}.sw-sfp-a{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 100%);}";
            $css .= "{$u}.sw-sfp-dot-a{background:#{$hex};box-shadow:0 0 5px rgba({$r},{$g},{$b},.9);}";
            $css .= "{$u}.sw-num-a{color:#{$nc};}";
            break;
        case 'error':
            $css .= "{$u}.sw-p-r{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 20%,#{$bl} 100%);}";
            $css .= "{$u}.sw-led-r{background:#{$hex};box-shadow:0 0 6px rgba({$r},{$g},{$b},.9),0 0 2px rgba({$r},{$g},{$b},.6);animation:sw-pulse 1.4s ease-in-out infinite;}";
            $css .= "{$u}.sw-sfp-r{border-color:#{$brd};background:linear-gradient(180deg,#{$bh} 0%,#{$bm} 100%);}";
            $css .= "{$u}.sw-sfp-dot-r{background:#{$hex};box-shadow:0 0 5px rgba({$r},{$g},{$b},.9);animation:sw-pulse 1.4s ease-in-out infinite;}";
            $css .= "{$u}.sw-num-r{color:#{$nc};}";
            break;
    }
    return $css;
};

// Chassis background — custom color (stored without # by CWidgetFieldColor) or default grey gradient
// Strip '#' for backward-compat with old text-field values that included it.
$chassis_color = ltrim(trim((string) ($fields['chassis_color'] ?? '')), '#');
if ($chassis_color !== '' && preg_match('/^[0-9a-fA-F]{6}$/i', $chassis_color)) {
    $r  = hexdec(substr($chassis_color, 0, 2));
    $g  = hexdec(substr($chassis_color, 2, 2));
    $b  = hexdec(substr($chassis_color, 4, 2));
    $hi = sprintf('%02x%02x%02x', min(255,(int)($r*1.35)), min(255,(int)($g*1.35)), min(255,(int)($b*1.35)));
    $lo = sprintf('%02x%02x%02x', (int)($r*.70), (int)($g*.70), (int)($b*.70));
    $css .= '.sw-outer.' . $widget_uid . ' .sw-chassis{background:linear-gradient(175deg,#' . $hi . ' 0%,#' . $chassis_color . ' 16%,#' . $lo . ' 100%);}';

    // Auto-contrast: override chassis text colours for light chassis backgrounds (luminance > 0.45)
    $lum = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
    if ($lum > 0.45) {
        $uid = '.sw-outer.' . $widget_uid;
        $css .= $uid . ' .sw-hdr-name{color:#0e1a28;}';
        $css .= $uid . ' .sw-hdr-model{color:#1a3050;}';
        $css .= $uid . ' .sw-hdr-ip{color:#1a3050;}';
        $css .= $uid . ' .sw-hdr{border-color:rgba(0,0,0,.25);}';
        $css .= $uid . ' .sw-alias{color:#1a2838;}';
        $css .= $uid . ' .sw-num-z{color:#3a4a60;}';
        $css .= $uid . ' .sw-sum{border-color:rgba(0,0,0,.2);}';
        $css .= $uid . ' .sw-sum-k{color:#1a2a40;}';
        $css .= $uid . ' .sw-sum-v{color:#0e1a28;}';
        $css .= $uid . ' .sw-sfp-block{border-color:#2a3a50;}';
        $css .= $uid . ' .sw-warn-icon{color:#7a4a00;background:rgba(180,100,0,.15);}';
        $css .= $uid . ' .sw-member-name{color:#0e1a28;}';
        $css .= $uid . ' .sw-member-stats{color:#1a3050;}';
        $css .= $uid . ' .sw-vendor{color:#16304a;background:rgba(255,255,255,.42);border-color:rgba(0,0,0,.18);}';
        $css .= $uid . ' .sw-vendor .dot{background:#1468c0;}';
        $css .= $uid . ' .sw-mgmt-tag{color:#2c4a66;}';
        $css .= $uid . ' .sw-mgmt-block{border-left-color:rgba(0,0,0,.22);}';
        $css .= $uid . ' .sw-chip{background:rgba(0,0,0,.18);border-color:rgba(255,255,255,.5);}';
        $css .= $uid . ' .sw-chip .lb{color:#2c4a66;}';
        $css .= $uid . ' .sw-chip .vl{color:#0e1a28;}';
        $css .= $uid . ' .sw-sumbar{background:linear-gradient(180deg,rgba(255,255,255,.55),rgba(255,255,255,.1));border-bottom-color:rgba(0,0,0,.2);}';
        $css .= $uid . ' .sw-gspk-wrap{border-top-color:rgba(0,0,0,.15);}';
        $css .= $uid . ' .sw-empty{color:#14243a;background:rgba(255,255,255,.35);}';
        $css .= $uid . ' .sw-err{color:#b02424;}';
        $css .= $uid . ' .sw-warn{color:#7a5200;}';
        $css .= $uid . ' .sw-poe::after{background:#c90;box-shadow:0 0 4px rgba(204,153,0,.9);}';
        $css .= $uid . ' .sw-hdx{color:#0e1a28;}';
    }
} else {
    $css .= '.sw-outer.' . $widget_uid . ' .sw-chassis{background:linear-gradient(175deg,#606b78 0%,#404c58 16%,#2c333c 100%);}';
}

// Port speed-tier and state colors — dynamic overrides scoped to this widget instance
foreach ([
    'color_1g'    => '',
    'color_100m'  => '100m',
    'color_10g'   => '10g',
    'color_alert' => 'alert',
    'color_error' => 'error',
] as $field => $tier) {
    $hex = ltrim(trim((string) ($fields[$field] ?? '')), '#');
    if ($hex !== '' && preg_match('/^[0-9a-fA-F]{6}$/i', $hex)) {
        $css .= $port_color_css($hex, $tier, $widget_uid);

        // Solid fills for port shape styles 1 & 2 (stepped/metal bodies + LED triangles)
        $su = '.sw-outer.' . $widget_uid;
        if ($tier === '')          $css .= "{$su} .sw-c-g{background:#{$hex};}";
        elseif ($tier === '100m')  $css .= "{$su} .sw-spd-100m.sw-c-g{background:#{$hex};}";
        elseif ($tier === '10g')   $css .= "{$su} .sw-spd-10g.sw-c-g{background:#{$hex};}";
        elseif ($tier === 'alert') $css .= "{$su} .sw-c-a{background:#{$hex};}";
        elseif ($tier === 'error') $css .= "{$su} .sw-c-r{background:#{$hex};}";
    }
    // Light chassis: dark port-number variants for readability on metal/silver
    if ($lum > 0.45) {
        $css .= $uid . ' .sw-num-g{color:#0f7a3a;}';
        $css .= $uid . ' .sw-num-a{color:#8a5200;}';
        $css .= $uid . ' .sw-num-r{color:#a02020;}';
    }
}

// Shape styles 1/2: widen port cells (34px SFP), let LED triangles overhang, stretch util bars
if ($port_shape !== 3) {
    $css .= '.sw-outer.' . $widget_uid . ' .sw-pw{width:34px;overflow:visible;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-ub{width:32px;}';
}

// Dynamic rules scoped to this widget instance via $widget_uid — prevents bleed across multiple switch widgets
$css .= '.sw-outer.' . $widget_uid . '{display:block;width:100%;padding:4px;box-sizing:border-box;zoom:' . $scale . ';background:transparent;}';
$css .= 'div:has(>.sw-outer.' . $widget_uid . '){background:transparent!important;box-shadow:none!important;}';

// Auto-fill (v1.8.7): stretch the panel to fill the widget height when zoom is 100%.
// Classic chassis: frame grows, port rows are distributed evenly. Sangfor/Sundray
// front-panel styles stretch to full frame height (content stays centered).
if (abs($scale - 1.0) < 0.0001) {
    $css .= '.sw-outer.' . $widget_uid . '{display:flex;flex-direction:column;height:100%;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-chassis{flex:1 1 auto;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-frame{flex:1 1 auto;align-items:stretch;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-frame>.sw-port-area{align-content:space-evenly;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-sangfor,.sw-outer.' . $widget_uid . ' .sw-sundray{flex:1 1 auto;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-sangfor{flex:0 0 auto;width:max-content;max-width:100%;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-sundray{flex:0 0 auto;width:max-content;max-width:100%;}';
    $css .= '.sw-outer.' . $widget_uid . ' .sw-sf-brand{align-self:center;}';
    // v1.8.12: port-count adaptive layout moved below (needs \$sw_indexed).
}

// Tooltip CSS — injected inside each hint so it applies in Zabbix's hint popup container
$tip_css = '.swt-wrap{font-family:monospace;min-width:170px;padding:8px 10px;'
         .     'background:#111820;border:1px solid #2a3a4a;border-radius:5px;'
         .     'box-shadow:0 4px 16px rgba(0,0,0,.7);}'
         . '.swt-name{font-size:12px;font-weight:700;color:#e8f4ff;margin-bottom:7px;'
         .     'border-bottom:1px solid #2a3a4a;padding-bottom:5px;}'
         . '.swt-g{display:grid;grid-template-columns:max-content 1fr;gap:4px 14px;font-size:11px;}'
         . '.swt-k{color:#7ab0d0;font-weight:600;}'
         . '.swt-v{color:#e8f4ff;font-weight:700;}'
         . '.swt-w{color:#ffcc44;font-size:10px;font-weight:700;margin-top:5px;}'
         . '.swt-sl{margin-top:9px;}'
         . '.swt-sl-lbl{font-size:9px;color:#7ab0d0;font-weight:600;margin-bottom:3px;}'
         . '.swt-spark{width:162px;height:28px;display:block;border-radius:2px;}';

// ── Tooltip builder ────────────────────────────────────────────────────────────
$make_tip = static function(int $pos, array $port, string $alias) use ($tip_css, $fmt_bw, $fmt_dur, $t, $fields): CDiv {
    $state     = $port['state'] ?? 'gray';
    $speed     = (int) ($port['speed_negotiated'] ?? 0);
    $iface     = (string) ($port['iface_name'] ?? ('Port ' . $pos));
    $label     = $alias !== '' ? $alias . '  (' . $iface . ')' : $iface;
    $sparkline = (string) ($port['sparkline'] ?? '');

    // Unique CSS class per port so sparkline data URLs don't collide.
    // Keyed by itemid — stacked members / multiple hosts repeat port numbers.
    $cid       = 'swt-s' . (((string) ($port['in_itemid'] ?? '')) !== ''
        ? (string) $port['in_itemid']
        : 'p' . $pos);
    $spark_css = $sparkline !== ''
        ? '.' . $cid . '{background-image:url("' . $sparkline . '");background-size:162px 28px;background-repeat:no-repeat;}'
        : '';

    // Normalize speed to Mbps: ifSpeed returns bps (1e9 for 1 Gbps); ifHighSpeed returns Mbps (1000 for 1 Gbps)
    $speed_mbps = $speed >= 1000000 ? (int) round($speed / 1e6) : $speed;

    // Speed label: show negotiated speed with unit
    $spd_label = 'N/A';
    if ($speed_mbps > 0) {
        $spd_label = $speed_mbps >= 1000 ? round($speed_mbps / 1000, 0) . ' Gbps' : $speed_mbps . ' Mbps';
    }

    // Port media: management / optical (SFP) / copper (RJ45)
    $pkind = (string) ($port['port_kind'] ?? '');
    if ($pkind === 'mgmt')                         $media = $t('MGMT');
    elseif ($pkind === 'fiber' || !empty($port['is_sfp'])) $media = 'SFP';
    else                                           $media = 'RJ45';
    $type_label = $media . ($speed_mbps >= 10000 ? ' 10G' : ($speed_mbps >= 1000 ? ' 1G' : ($speed_mbps >= 100 ? ' 100M' : '')));

    // Stats grid
    $grid_rows = [
        $t('Type')     => $type_label,
        $t('Status')   => strtoupper($t($state)),
        $t('Speed')    => $spd_label,
        $t('RX')       => $fmt_bw((float) ($port['bw_in']  ?? 0.0)),
        $t('TX')       => $fmt_bw((float) ($port['bw_out'] ?? 0.0)),
        // Utilization of BOTH directions — a port can be TX-saturated while RX
        // is idle (e.g. uplink sending 976 Mbps of 1 Gbps): showing only RX
        // printed "0.0%" next to a ">80% utilization" alarm.
        $t('Util')     => '↓' . number_format((float) ($port['util_pct'] ?? 0.0), 1) . '% ↑'
                        . number_format((float) ($port['util_pct_out'] ?? 0.0), 1) . '%',
    ];
    // Cumulative error packets of raw counters (no per-second preprocessing on
    // the item) — informational only, it never drives the port colour.
    if (($err_total = (int) ($port['error_total'] ?? 0)) > 0) {
        $grid_rows[$t('Err')] = number_format($err_total);
    }
    // "Down for" — only when the LINK is actually down: from the history-resolved
    // flip time, or the exact problem start when a link-down trigger is active.
    // Items.lastclock (last poll) used to be shown here → constant wrong "1 min".
    // When the link is UP but a non-link problem is active (e.g. utilization),
    // show "Problem for" instead — the port is not offline.
    if (($port['status'] ?? '') !== 'up') {
        $ps = (int) ($port['problem_since'] ?? 0);
        $lc = (int) ($port['last_change'] ?? 0);
        $since = $ps > 0 ? $ps : $lc;
        if ($since > 0) {
            $grid_rows[$t('Down for')] = (($ps <= 0 && ($port['down_since_floor'] ?? false)) ? '≥ ' : '')
                . $fmt_dur(time() - $since);
        }
    } elseif (($ps = (int) ($port['problem_since'] ?? 0)) > 0) {
        $grid_rows[$t('Problem for')] = $fmt_dur(time() - $ps);
    }
    if ($port['poe_delivering'] ?? false) {
        $poe_mw = $port['poe_power_mw'] ?? null;
        $grid_rows['PoE'] = ($poe_mw !== null) ? number_format($poe_mw / 1000, 1) . ' W' : $t('Delivering');
    }
    if ($port['half_duplex']    ?? false) $grid_rows[$t('Duplex')] = $t('Half (!)');
    if (($sfp_rxp = $port['sfp_rx_pwr'] ?? null) !== null) $grid_rows[$t('Opt RX')] = number_format((float) $sfp_rxp, 1) . ' dBm';
    if (($sfp_txp = $port['sfp_tx_pwr'] ?? null) !== null) $grid_rows[$t('Opt TX')] = number_format((float) $sfp_txp, 1) . ' dBm';

    $grid = (new CDiv())->addClass('swt-g');
    foreach ($grid_rows as $k => $v) {
        $grid->addItem((new CSpan($k . ':'))->addClass('swt-k'));
        $grid->addItem((new CSpan($v))->addClass('swt-v'));
    }

    // Side-by-side RX+TX sparkline — labels embedded in SVG (inside-out before addItem)
    $spark_section = null;
    if ($sparkline !== '') {
        $spark_min = (int) ($fields['sparkline_minutes'] ?? 30);
        $spark_lbl = $spark_min >= 60
            ? $t('Traffic') . ' — ' . round($spark_min / 60, 1) . ' ' . $t('h')
            : $t('Traffic') . ' — ' . $spark_min . ' ' . $t('min');
        $lbl  = (new CDiv($spark_lbl))->addClass('swt-sl-lbl');
        $bar  = (new CDiv())->addClass('swt-spark ' . $cid);
        $spark_section = (new CDiv())->addClass('swt-sl');
        $spark_section->addItem($lbl);
        $spark_section->addItem($bar);
    }

    // Assemble tooltip (inside-out: all children complete before addItem)
    $name_div = (new CDiv($label))->addClass('swt-name');

    $tip = (new CDiv())->addClass('swt-wrap');
    $tip->addItem(new CTag('style', true, $tip_css . $spark_css));
    $tip->addItem($name_div);
    $tip->addItem($grid);
    // Active trigger description first — it is the authoritative reason the
    // port is amber/red (e.g. "带宽利用率过高（超过 90%）").
    $tdesc = trim((string) ($port['trigger_desc'] ?? ''));
    if ($tdesc !== '' && ($state === 'amber' || $state === 'red')) {
        $tip->addItem((new CDiv('! ' . $tdesc))->addClass('swt-w'));
    }
    foreach ((array) ($port['warnings'] ?? []) as $w) {
        $tip->addItem((new CDiv('! ' . $w))->addClass('swt-w'));
    }
    if ($spark_section !== null) {
        $tip->addItem($spark_section);
    }
    return $tip;
};

// Speed-tier class for solid fills / LED triangles — '' = 1 Gbps base,
// ' sw-spd-100m' (amber tint), ' sw-spd-10g' (blue tint)
$spd_cls_of = static function(?array $p): string {
    if ($p === null) return '';
    $v = (int) ($p['speed_negotiated'] ?? 0);
    $m = $v >= 1000000 ? (int) round($v / 1e6) : $v;
    if ($m >= 10000) return ' sw-spd-10g';
    if ($m > 0 && $m <= 100) return ' sw-spd-100m';
    return '';
};

// ── Shape port cell builder (styles 1 & 2) ────────────────────────────────────
// $row: 0 = top row, 1 = bottom row. RJ45: bottom row flipped (tab down);
// SFP: opposite — top row flipped. LED triangles: up-tri = own state (always
// rendered); inverted tri = paired bottom port (top row of 2-row layout only).
// Triangles are speed-tinted (100M amber / 10G blue) and blink on up + error.
$make_shape_pw = static function(int $pos, ?array $port, string $alias, bool $is_sfp, int $row, bool $tris, ?array $pair_port, string $hid) use ($sfx, $make_tip, $spd_cls_of, $show_port_nums, $show_port_lbls, $port_shape): CDiv {
    $state = $port !== null ? ($port['state'] ?? 'gray') : 'gray';
    $s     = $sfx($state);
    $down  = $is_sfp ? ($row === 0) : ($row === 1);

    $poe_on = ($port !== null && ($port['poe_delivering'] ?? false));

    $shape = (new CDiv())->addClass('sw-shape ' . ($is_sfp ? 'sw-shape-sfp' : 'sw-shape-rj') . ($down ? ' sw-down' : ''));
    if ($port_shape === 2) {
        $shape->addClass('sw-s2');
    }
    if ($poe_on) {
        $shape->addClass('sw-poe');
    }

    // Clipped body — complete before addItem (inside-out rule)
    $body = (new CDiv())->addClass('sw-body ' . ($is_sfp ? 'sw-body-sfp' : 'sw-body-rj') . ($down ? ' sw-down' : ''));
    if ($port_shape === 1) {
        $body->addClass('sw-c-' . $s);
        $spd_val  = (int) ($port['speed_negotiated'] ?? 0);
        $spd_mbps = $spd_val >= 1000000 ? (int) round($spd_val / 1e6) : $spd_val;
        if ($spd_mbps >= 10000)                    $body->addClass('sw-spd-10g');
        elseif ($spd_mbps > 0 && $spd_mbps <= 100) $body->addClass('sw-spd-100m');
    } else {
        // Style 2: metal inner — highlight, state-colored socket, 8 gold pins (RJ45 only).
        // The socket is filled with the state color like style 1 bodies;
        // offline (gray) keeps the dark socket look.
        $in = (new CDiv())->addClass('sw-s2-in');
        $in->addItem((new CDiv())->addClass('sw-s2-hl'));
        $in->addItem((new CDiv())->addClass('sw-s2-socket sw-c-' . $s . $spd_cls_of($port)));
        if (!$is_sfp) {
            for ($pin = 0; $pin < 8; $pin++) {
                $p = (new CDiv())->addClass('sw-s2-pin');
                $p->setAttribute('style', 'left:' . (21 + $pin * 8.25) . '%;');
                $in->addItem($p);
            }
        }
        $body->addItem($in);
    }
    $shape->addItem($body);

    // LED triangles — up-tri = own status (1-row: every port; 2-row: top row
    // only), inverted down-tri = paired bottom port; speed-tinted, blink on up/error
    if ($tris) {
        $own = (new CDiv())->addClass('sw-tri sw-tri-up' . ($is_sfp ? ' sw-tri-sfp' : '') . ' sw-c-' . $s . $spd_cls_of($port) . ($state !== 'gray' ? ' sw-tri-lit' : ''));
        $shape->addItem($own);
        if ($pair_port !== null) {
            $p_state = (string) ($pair_port['state'] ?? 'gray');
            $pair = (new CDiv())->addClass('sw-tri sw-tri-down' . ($is_sfp ? ' sw-tri-sfp' : '') . ' sw-c-' . $sfx($p_state) . $spd_cls_of($pair_port) . ($p_state !== 'gray' ? ' sw-tri-lit' : ''));
            $shape->addItem($pair);
        }
    }

    // Utilization bar (RX/TX segments) — width stretched to 32px via scoped CSS
    $util_rx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct']     ?? 0.0) / 10));
    $util_tx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct_out'] ?? 0.0) / 10));
    $util_bar = (new CDiv())->addClass('sw-ub');
    $util_bar->addItem((new CDiv())->addClass('sw-ubr sw-ubw' . $util_rx_w));
    $util_bar->addItem((new CDiv())->addClass('sw-ubt sw-ubw' . $util_tx_w));

    $pw   = (new CDiv())->addClass('sw-pw');
    $slot = (new CDiv())->addClass('sw-slot');
    $slot->addItem($shape);
    $pw->addItem($slot);
    $pw->addItem($util_bar);
    if ($show_port_nums) {
        $num_text = $poe_on ? ('⚡' . $pos) : (string) $pos;
        $pw->addItem((new CDiv($num_text))->addClass('sw-num sw-num-' . $s));
    }
    if ($show_port_lbls) {
        $a = (new CDiv($alias))->addClass('sw-alias');
        if ($alias !== '') $a->setAttribute('title', $alias);
        $pw->addItem($a);
    }
    if ($port !== null && method_exists($pw, 'setHint')) {
        $pw->setHint($make_tip($pos, $port, $alias), '', false);
    }
    if ($port !== null && $hid !== '') {
        $itemid = (string) ($port['in_itemid'] ?? '');
        $outid  = (string) ($port['out_itemid'] ?? '');
        if ($itemid !== '') {
            $pw->setAttribute('data-href', 'history.php?action=showgraph&itemids[]=' . $itemid . ($outid !== '' ? '&itemids[]=' . $outid : ''));
        }
    }
    return $pw;
};

// ── Build chassis content inside-out ──────────────────────────────────────────
// Rule: every CDiv must be fully populated BEFORE being passed to addItem().

$outer = (new CDiv())->addClass('sw-outer')->addClass($widget_uid)
    ->setAttribute('data-uid', $widget_uid);

// Manual aliases override SNMP aliases — format: "1=Uplink, 3=ESX01, 4-6=VLAN1, 5=Core"
$apply_manual_aliases = static function(array $port_aliases) use ($fields): array {
    $manual_raw = trim((string) ($fields['port_aliases_manual'] ?? ''));
    if ($manual_raw === '') return $port_aliases;
    foreach (explode(',', $manual_raw) as $pair) {
        $parts = explode('=', $pair, 2);
        if (count($parts) === 2) {
            $key = trim($parts[0]);
            $lbl = trim($parts[1]);
            if ($lbl === '') continue;
            if (strpos($key, '-') !== false) {
                // Range syntax: "4-6=Label" expands to ports 4, 5, 6
                [$from, $to] = explode('-', $key, 2);
                $from = (int) $from;
                $to   = (int) $to;
                if ($from > 0 && $to >= $from) {
                    for ($p = $from; $p <= $to; $p++) {
                        $port_aliases[$p] = $lbl;
                    }
                }
            } else {
                $pnum = (int) $key;
                if ($pnum > 0) {
                    $port_aliases[$pnum] = $lbl;
                }
            }
        }
    }
    return $port_aliases;
};

// One chassis per host: an explicit host selection renders a single chassis;
// host group selection renders every member host of the group.
if ($error !== null) {

    $chassis = (new CDiv())->addClass('sw-chassis');
    // CDiv escapes its text already — no manual htmlspecialchars here.
    $chassis->addItem((new CDiv('Error: ' . $error))->addClass('sw-empty sw-err'));
    $outer->addItem($chassis);

} elseif ($no_host) {

    $chassis = (new CDiv())->addClass('sw-chassis');
    $chassis->addItem((new CDiv($t('Select a host or host group in widget settings.')))->addClass('sw-empty'));
    $outer->addItem($chassis);

} else {
  // Apply the persisted drag order: hosts listed in the order file render in
  // that sequence; hosts added later keep their natural order behind them, and
  // stale entries are ignored (dropped on the next drag save). The order key
  // is the host's hostid (rename-proof, duplicate-safe); entries in the legacy
  // hostname format keep working until the next save rewrites the file.
  if (count($hosts) > 1 && $sw_order_map !== []) {
      $sw_max = count($sw_order_map) + count($hosts) + 10;
      $sw_pos_of = static function(array $h, string $fallback_name, int $pos) use ($sw_order_map, $sw_max): int {
          $hid = (string) ($h['hostid'] ?? '');
          if ($hid !== '' && array_key_exists($hid, $sw_order_map)) {
              return $sw_order_map[$hid];
          }
          $n = trim((string) ($h['summary']['hostname'] ?? ''));
          if ($n === '') $n = trim((string) ($h['name'] ?? ''));
          if ($n === '') $n = $fallback_name;
          if (array_key_exists($n, $sw_order_map)) {
              return $sw_order_map[$n];
          }
          return $sw_max + $pos;
      };
      $sw_indexed = [];
      $sw_pos = 0;
      foreach ($hosts as $h) {
          $sw_indexed[] = [$h, $sw_pos++];
      }
      usort($sw_indexed, static function(array $a, array $b) use ($sw_pos_of, $widget_name): int {
          return ($sw_pos_of($a[0], $widget_name, $a[1]) <=> $sw_pos_of($b[0], $widget_name, $b[1]))
              ?: ($a[1] <=> $b[1]);
      });
      $hosts = array_column($sw_indexed, 0);
  }

  // v1.8.12: port-count adaptive layout. RJ45 (copper) count comes from the
  // device (DataFetcher reads real interfaces). >=48 ports -> core split
  // layout (44px cells, blocks stretch, rows spread); fewer ports -> 3-layer
  // fill layout (cells share the full width, ports scale up).
  $max_rj = 0;
  foreach ($hosts as $h) {
      $rj = 0;
      foreach (($h['ports'] ?? []) as $p) {
          $kind = (string) ($p['port_kind'] ?? '');
          if ($kind === 'mgmt' || $kind === 'fiber' || !empty($p['is_sfp'])) continue;
          $rj++;
      }
      $max_rj = max($max_rj, $rj);
  }
  $l2 = '.sw-outer.' . $widget_uid;
  if ($max_rj >= 48) {
      // Core layout: compact 44px cells, both blocks stretch full height,
      // second row sits at the bottom.
      $css .= $l2 . ' .sw-port-area{flex:1 1 auto;width:auto;min-width:0;align-content:space-between;gap:10px 2px;padding:6px 8px;}';
      $css .= $l2 . ' .sw-rj-block{flex:1 1 auto;}';
      $css .= $l2 . ' .sw-row{flex:1 1 0;align-items:center;justify-content:flex-start;}';
      $css .= $l2 . ' .sw-pw{flex:1 1 0;width:auto;min-width:0;max-width:44px;}';
      $css .= $l2 . ' .sw-p{width:62%;height:auto;aspect-ratio:18/16;max-height:calc(100% - 26px);}';
      $css .= $l2 . ' .sw-num{font-size:8.5px;}';
      $css .= $l2 . ' .sw-port-area{align-items:stretch;align-content:stretch;}';
      $css .= $l2 . ' .sw-rj-block{align-content:space-between;justify-content:space-between;}';
      $css .= $l2 . ' .sw-sfp-block{align-content:space-between;justify-content:space-between;}';
  } else {
      // 3-layer fill layout: RJ45 block stretches, cells share the full
      // panel width and scale up (height-driven), SFP stays natural width.
      $css .= $l2 . ' .sw-port-area{flex:1 1 auto;width:auto;min-width:0;align-content:space-between;gap:12px 8px;padding:6px 8px;}';
      $css .= $l2 . ' .sw-rj-block{flex:1 1 auto;}';
      $css .= $l2 . ' .sw-row{flex:1 1 0;align-items:center;justify-content:flex-start;margin-left:0;}';
      $css .= $l2 . ' .sw-pw{flex:1 1 0;width:auto;min-width:0;max-width:none;}';
      $css .= $l2 . ' .sw-p{width:auto;height:calc(100% - 24px);max-width:70%;max-height:none;}';
      $css .= $l2 . ' .sw-num{font-size:8.5px;}';
      $css .= $l2 . ' .sw-port-area{align-items:stretch;align-content:stretch;}';
      $css .= $l2 . ' .sw-rj-block{align-content:space-between;justify-content:space-between;}';
      $css .= $l2 . ' .sw-sfp-block{align-content:space-between;justify-content:space-between;}';
      $css .= $l2 . ' .sw-row{align-items:stretch;}';
  }
  foreach ($hosts as $h) {
    $hostid           = (string) ($h['hostid'] ?? '');
    $ports            = $h['ports']            ?? [];
    $summary          = $h['summary']          ?? [];
    $port_aliases     = $apply_manual_aliases($h['port_aliases'] ?? []);
    // Multiple hosts: label each chassis with its host name; single host keeps the widget name
    $hdr_name = trim((string) ($summary['hostname'] ?? ''));
    if ($hdr_name === '') $hdr_name = trim((string) ($h['name'] ?? ''));
    if ($hdr_name === '') $hdr_name = $widget_name;

    $chassis = (new CDiv())->addClass('sw-chassis');
    if ($hostid !== '') {
        $chassis->setAttribute('data-hostid', $hostid);
    }

    if (empty($ports)) {
        $chassis->addItem((new CDiv(
            'No ports found — verify item key patterns match your Zabbix items.'
        ))->addClass('sw-empty sw-warn'));
        $outer->addItem($chassis);
        continue;
    }

    // ── Collect active-trigger ports for chassis warning indicator ────────────
    $warn_list = [];
    foreach ($ports as $wpos => $wport) {
        if (!empty($wport['has_active_trigger'])) {
            $walias = $port_aliases[$wpos] ?? '';
            $wiface = (string) ($wport['iface_name'] ?? $wpos);
            $wname  = $walias !== '' ? $walias . ' (' . $wiface . ')' : $wiface;
            $wdesc  = trim((string) ($wport['trigger_desc'] ?? ''));
            $warn_list[] = $wname . ($wdesc !== '' ? ': ' . $wdesc : '');
        }
    }

    // ── Header ────────────────────────────────────────────────────────────────
    $hdr = (new CDiv())->addClass('sw-hdr');
    $hdr_left = (new CDiv())->addClass('sw-hdr-left');
    $hdr_left->addItem((new CDiv($hdr_name))->addClass('sw-hdr-name'));
    // Vendor chip — auto-detected brand (Huawei / H3C / Sangfor…)
    $vendor = trim((string) ($summary['vendor'] ?? ''));
    // Hosts without SNMP identity items (e.g. Sangfor AD) fall back to the
    // explicit sv_panel host tag first, then the host name text — so any
    // panel device still gets its faceplate even when sysDescr items are
    // absent from the host's templates.
    if ($vendor === '') {
        $brand_by = [
            'sangfor' => '深信服', 'sinfor' => '深信服', 'atrust' => '深信服', '深信服' => '深信服',
            'sundray' => '信锐', '信锐' => '信锐',
            'qianxin' => '奇安信', '奇安信' => '奇安信',
            'h3c' => '华三', 'comware' => '华三', '华三' => '华三',
            'huawei' => '华为', '华为' => '华为',
        ];
        $panel_tag = strtolower(trim((string) ($h['tags']['sv_panel'] ?? '')));
        if ($panel_tag !== '' && isset($brand_by[$panel_tag])) {
            $vendor = $brand_by[$panel_tag];
        } else {
            $hname = trim((string) ($h['name'] ?? ''));
            foreach ($brand_by as $needle => $brand) {
                if ($hname !== '' && stripos($hname, $needle) !== false) {
                    $vendor = $brand;
                    break;
                }
            }
        }
    }
    if ($vendor !== '') {
        $vchip = (new CDiv())->addClass('sw-vendor');
        $vchip->addItem((new CTag('span', true))->addClass('dot'));
        $vchip->addItem(new CSpan($vendor));
        $hdr_left->addItem($vchip);
    }
    // Model — shown to the right of the hostname when available
    $model = trim((string) ($summary['model'] ?? ''));
    if ($model !== '') {
        $hdr_left->addItem((new CDiv($model))->addClass('sw-hdr-model'));
    }
    $hdr->addItem($hdr_left);

    if ($warn_list !== []) {
        $wtip = (new CDiv())->addClass('swt-wrap');
        $wtip->addItem(new CTag('style', true, $tip_css));
        $wtip->addItem((new CDiv($t('Active Problems') . ' (' . count($warn_list) . ')'))->addClass('swt-name'));
        foreach ($warn_list as $wline) {
            $wtip->addItem((new CDiv('⚠ ' . $wline))->addClass('swt-w'));
        }
        $wicon = (new CDiv('⚠ ' . count($warn_list)))->addClass('sw-warn-icon');
        if (method_exists($wicon, 'setHint')) {
            $wicon->setHint($wtip, '', false);
        }
        $hdr->addItem($wicon);
    }

    if (!empty($summary['ip'])) {
        $hdr->addItem((new CDiv('IP: ' . $summary['ip']))->addClass('sw-hdr-ip'));
    }

    // Row assignment: returns 0 (top) or 1 (bottom) for port index $idx out of $total.
    // Sequential: first half → top, second half → bottom.
    // Staggered:  odd → top, even → bottom (default Cisco style).
    // port_inverted flips whichever rule is active.
    $row_of = static function(int $idx, int $total) use ($port_rows, $port_inverted, $port_sequential): int {
        if ($port_rows <= 1) return 0;
        $in_bottom = $port_sequential ? ($idx > (int) ceil($total / 2)) : ($idx % 2 === 0);
        return (int) ($port_inverted ? !$in_bottom : $in_bottom);
    };

    // Unified classic (style 3) port-cell builder — RJ45 and SFP variants
    $make_classic_pw = static function(array $port, int $disp_num, bool $is_sfp, string $alias) use ($sfx, $make_tip, $show_port_nums, $show_port_lbls, $hostid): CDiv {
        $state = (string) ($port['state'] ?? 'gray');
        $s     = $sfx($state);

        $speed_val  = (int) ($port['speed_negotiated'] ?? 0);
        $speed_mbps = $speed_val >= 1000000 ? (int) round($speed_val / 1e6) : $speed_val;
        $spd_cls    = '';
        if ($speed_mbps >= 10000)       $spd_cls = ' sw-spd-10g';
        elseif ($speed_mbps <= 100 && $speed_mbps > 0) $spd_cls = ' sw-spd-100m';

        $poe_on  = !empty($port['poe_delivering']);
        $poe_cls = $poe_on ? ' sw-poe' : '';
        $hdx_cls = !empty($port['half_duplex']) ? ' sw-hdx' : '';

        if ($is_sfp) {
            $card = (new CDiv())->addClass('sw-sfp sw-sfp-' . $s . $spd_cls . $poe_cls . $hdx_cls);
            $card->addItem((new CDiv())->addClass('sw-sfp-dot sw-sfp-dot-' . $s));
        } else {
            $card = (new CDiv())->addClass('sw-p sw-p-' . $s . $spd_cls . $poe_cls . $hdx_cls);
            $card->addItem((new CDiv())->addClass('sw-led sw-led-' . $s));
        }

        $util_rx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct']     ?? 0.0) / 10));
        $util_tx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct_out'] ?? 0.0) / 10));
        $util_bar = (new CDiv())->addClass('sw-ub');
        $util_bar->addItem((new CDiv())->addClass('sw-ubr sw-ubw' . $util_rx_w));
        $util_bar->addItem((new CDiv())->addClass('sw-ubt sw-ubw' . $util_tx_w));

        $pw = (new CDiv())->addClass('sw-pw');
        $pw->addItem($card);
        $pw->addItem($util_bar);
        if ($show_port_nums) {
            $num_text = $poe_on ? ('⚡' . $disp_num) : (string) $disp_num;
            $pw->addItem((new CDiv($num_text))->addClass('sw-num sw-num-' . $s));
        }
        if ($show_port_lbls) {
            $a = (new CDiv($alias))->addClass('sw-alias');
            if ($alias !== '') $a->setAttribute('title', $alias);
            $pw->addItem($a);
        }
        if (method_exists($pw, 'setHint')) {
            $pw->setHint($make_tip($disp_num, $port, $alias), '', false);
        }
        $itemid = (string) ($port['in_itemid'] ?? '');
        $outid  = (string) ($port['out_itemid'] ?? '');
        if ($itemid !== '' && $hostid !== '') {
            $pw->setAttribute('data-href', 'history.php?action=showgraph&itemids[]=' . $itemid . ($outid !== '' ? '&itemids[]=' . $outid : ''));
        }
        return $pw;
    };

    // Build one RJ45/SFP block (rows of port cells) from a map of
    // global pos => display number, in display order. Column pairing drives
    // the LED triangles on shape styles 1/2.
    $build_block = static function(array $dnums, bool $is_sfp) use ($ports, $port_aliases, $row_of, $port_rows, $port_shape, $hostid, $make_shape_pw, $make_classic_pw): CDiv {
        $rows = [];
        for ($r = 0; $r < $port_rows; $r++) {
            $rows[$r] = (new CDiv())->addClass('sw-row');
        }

        $n    = count($dnums);
        $rc   = [];
        $next = [0, 0];
        $i    = 0;
        foreach ($dnums as $gpos => $dnum) {
            $i++;
            $r = $row_of($i, $n);
            $rc[$i] = [$r, $next[$r]++, $gpos];
        }
        $bypc = [];
        foreach ($rc as $bi => $rcv) {
            $bypc[$rcv[0]][$rcv[1]] = $bi;
        }

        foreach ($rc as $bi => [$r, $c, $gpos]) {
            $port  = $ports[$gpos] ?? [];
            $alias = $port_aliases[$gpos] ?? '';
            $dnum  = (int) $dnums[$gpos];

            // Styles 1 & 2 — stepped / metal shapes with column-paired LED triangles
            // (2-row: top row only; 1-row: own up-tri on every port)
            if ($port_shape !== 3) {
                $show_tris = ($port_rows === 2) ? ($r === 0) : true;
                $pair_port = null;
                if ($port_rows === 2 && $r === 0 && isset($bypc[1][$c])) {
                    $pair_port = $ports[$rc[$bypc[1][$c]][2]] ?? [];
                }
                $rows[$r]->addItem($make_shape_pw($dnum, $port, $alias, $is_sfp, $r, $show_tris, $pair_port, $hostid));
                continue;
            }

            $rows[$r]->addItem($make_classic_pw($port, $dnum, $is_sfp, $alias));
        }

        $block = (new CDiv())->addClass($is_sfp ? 'sw-sfp-block' : 'sw-rj-block');
        foreach ($rows as $row) {
            $block->addItem($row);
        }
        return $block;
    };

    // ── Summary chip bar builders ─────────────────────────────────────────────
    // Feather-style line icon (currentColor, sized to 15px by the .ic class).
    $icon = static function(string ...$ds): CTag {
        $svg = (new CTag('svg', true))
            ->setAttribute('viewBox', '0 0 24 24')->setAttribute('fill', 'none')
            ->setAttribute('stroke', 'currentColor')->setAttribute('stroke-width', '2')
            ->setAttribute('stroke-linecap', 'round')->setAttribute('stroke-linejoin', 'round')
            ->addClass('ic');
        foreach ($ds as $d) {
            $svg->addItem((new CTag('path', true))->setAttribute('d', $d));
        }
        return $svg;
    };

    // One summary chip: icon + stacked label/value; state = good|warn|bad|''.
    $chip = static function(CTag $ic, string $lb, string $vl, string $state = ''): CDiv {
        $c = (new CDiv())->addClass('sw-chip' . ($state !== '' ? ' ' . $state : ''));
        $c->addItem($ic);
        $txt = (new CDiv())->addClass('txt');
        $txt->addItem((new CDiv($lb))->addClass('lb'));
        $txt->addItem((new CDiv($vl))->addClass('vl'));
        $c->addItem($txt);
        return $c;
    };

    // Build the summary bar: port counts + uptime/serial/CPU/memory/temp/PoE/fans.
    $build_sumbar = static function(array $ports, array $sum) use ($t, $icon, $chip): CDiv {
        $total = count($ports); $up = 0;
        foreach ($ports as $p) { if (($p['status'] ?? '') === 'up') $up++; }
        $down = $total - $up;
        $bar  = (new CDiv())->addClass('sw-sumbar');

        $bar->addItem($chip(
            $icon('M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z'),
            $t('Ports'), $up . ' / ' . $total, $down > 0 ? 'warn' : 'good'));

        if (($sum['uptime'] ?? '') !== '') {
            $bar->addItem($chip(
                $icon('M12 22a10 10 0 100-20 10 10 0 000 20z', 'M12 6v6l4 2'),
                $t('Uptime'), (string) $sum['uptime']));
        }
        if (($sum['serial'] ?? '') !== '') {
            $bar->addItem($chip(
                $icon('M4 9h16M4 15h16M10 3L8 21M16 3l-2 18'),
                $t('Serial'), (string) $sum['serial']));
        }
        if (($sum['cpu'] ?? '') !== '') {
            $bar->addItem($chip(
                $icon('M6 6h12v12H6z', 'M9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4'),
                $t('CPU'), (string) $sum['cpu'] . '%'));
        }
        if (($sum['memory'] ?? '') !== '') {
            $bar->addItem($chip(
                $icon('M4 11V8a2 2 0 012-2h12a2 2 0 012 2v6M6 19v-3M10 19v-3M14 19v-3M18 19v-3', 'M7 11h.01M11 11h.01M15 11h.01M19 11h.01'),
                $t('Memory'), (string) $sum['memory'] . '%'));
        }
        if (($sum['temperature'] ?? '') !== '') {
            $bar->addItem($chip(
                $icon('M14 14.76V5a2 2 0 10-4 0v9.76a4 4 0 104 0z'),
                $t('Temp'), (string) $sum['temperature'] . '°C',
                !empty($sum['temperature_alarm']) ? 'bad' : ''));
        }
        if (($sum['poe_total'] ?? '') !== '') {
            $pv = (string) $sum['poe_total'];
            $pv .= (($sum['poe_max'] ?? '') !== '') ? ' / ' . (string) $sum['poe_max'] . ' W' : ' W';
            $bar->addItem($chip(
                $icon('M13 2L3 14h9l-1 8 10-12h-9l1-8z'),
                $t('PoE'), $pv));
        }
        if (($sum['fan_status'] ?? '') !== '') {
            $fbad = ((int) ($sum['fan_failed'] ?? 0) > 0);
            $bar->addItem($chip(
                $icon('M12 12m-8 0a8 8 0 1016 0 8 8 0 10-16 0',
                      'M12 12m-1.5 0a1.5 1.5 0 103 0 1.5 1.5 0 10-3 0',
                      'M12 10.5C11 8 11.5 6 13 5', 'M13.5 12c2.5-1 4-.5 5 1', 'M10.5 12c-2.5 1-4 .5-5-1'),
                $t('Fans'), $fbad ? (string) $sum['fan_status'] : $t('Normal'),
                $fbad ? 'bad' : 'good'));
        }
        return $bar;
    };

    // Build the management-port block (its own labelled row under the data ports).
    $build_mgmt = static function(array $mgmt_map) use ($build_block, $t): CDiv {
        $wrap = (new CDiv())->addClass('sw-mgmt-block');
        $row  = (new CDiv())->addClass('sw-mgmt-row');
        $row->addItem((new CDiv($t('MGMT')))->addClass('sw-mgmt-tag'));
        $row->addItem($build_block($mgmt_map, false));
        $wrap->addItem($row);
        return $wrap;
    };

    // ── Sangfor / security-appliance image panel ─────────────────────────────
    // Auto-detected vendor 深信服 → render the real AD-1000 front-panel image
    // with one hotspot per physical jack (MANAGE + 1..7). Every other brand
    // keeps the classic programmatic panel — nothing else changes.
    $is_sangfor = ($vendor === '深信服');
    $is_sundray = ($vendor === '信锐');
    $is_qianxin = ($vendor === '奇安信');
    $make_sangfor_panel = static function(array $ports, array $aliases) use ($t, $sfx, $make_tip, $summary, $spd_cls_of): CDiv {
        $wrap = (new CDiv())->addClass('sw-sangfor');

        // Corner mounting screws — faceplate hardware detail
        foreach (['tl', 'tr', 'bl', 'br'] as $sc) {
            $wrap->addItem((new CDiv())->addClass('sw-sf-screw ' . $sc));
        }

        // Brand column — logo + wordmark lockup and the model tag (when detected)
        $brand  = (new CDiv())->addClass('sw-sf-brand');
        $lockup = (new CDiv())->addClass('sw-sf-lockup');
        $lockup->addItem((new CTag('img', true))
            ->setAttribute('src', 'modules/switch_visual/assets/img/sangfor_logo.png')
            ->setAttribute('alt', 'Sangfor'));
        $lockup->addItem(new CSpan('SANGFOR'));
        $brand->addItem($lockup);
        $sf_model = trim((string) ($summary['model'] ?? ''));
        if ($sf_model !== '') {
            $brand->addItem((new CDiv($sf_model))->addClass('sw-sf-model'));
        }
        $wrap->addItem($brand);

        // Thin metal seam between the brand block and the port bay
        $wrap->addItem((new CDiv())->addClass('sw-sf-div'));

        // Categorize and sort ports automatically:
        // 1. CONSOLE, USB, MANAGE first
        // 2. Then regular ports sorted by port number
        $ordered = [];
        $mgmt_ports = [];
        $normal_ports = [];
        foreach ($ports as $pos => $p) {
            $iface = (string) ($p['iface_name'] ?? '');
            $low   = strtolower($iface);
            if (strpos($low, 'console') !== false) {
                $mgmt_ports['CONSOLE'] = ['pos' => (int) $pos, 'iface' => $iface];
                continue;
            }
            if (strpos($low, 'usb') !== false) {
                $mgmt_ports['USB'] = ['pos' => (int) $pos, 'iface' => $iface];
                continue;
            }
            if ($low === 'eth0' || strpos($low, 'manage') !== false || strpos($low, 'mgmt') !== false) {
                $mgmt_ports['MANAGE'] = ['pos' => (int) $pos, 'iface' => $iface];
                continue;
            }
            // Regular data port: extract port number
            $n = 0;
            if (preg_match('/(?:eth|ethernet|ge\d*\/\d*\/|gigabitethernet\d*\/\d*\/)(\d+)/i', $iface, $m)) {
                $n = (int) $m[1];
            } else {
                // fallback: use position as order
                $n = (int) $pos;
            }
            $normal_ports[] = ['num' => $n, 'pos' => (int) $pos, 'iface' => $iface];
        }
        // Sort normal ports by port number
        usort($normal_ports, fn($a, $b) => $a['num'] <=> $b['num']);

        // Build final ordered list: [['label' => 'CONSOLE', 'pos' => x], ...]
        $ordered = [];
        foreach (['CONSOLE', 'USB', 'MANAGE'] as $special) {
            if (isset($mgmt_ports[$special])) {
                $ordered[] = ['label' => $special, 'pos' => $mgmt_ports[$special]['pos']];
            }
        }
        foreach ($normal_ports as $np) {
            $ordered[] = ['label' => (string) $np['num'], 'pos' => $np['pos']];
        }

        $row = (new CDiv())->addClass('sw-sf-row');
        foreach ($ordered as $item) {
            $label = $item['label'];
            $pos   = $item['pos'];
            $port  = $ports[$pos] ?? [];
            $state = ($port !== []) ? (string) ($port['state'] ?? 'z') : 'z';
            $s     = $sfx($state);
            $cell  = (new CDiv())->addClass('sw-sf-port');

            // Style-2 RJ45 (same classes as the switch layout): stepped metal
            // shell + state-colored socket with 8 gold pins; the socket itself
            // blinks on up/error (scoped CSS below — no status triangle here)
            $shape = (new CDiv())->addClass('sw-shape sw-shape-rj sw-s2');
            $body  = (new CDiv())->addClass('sw-body sw-body-rj');
            $in    = (new CDiv())->addClass('sw-s2-in');
            $in->addItem((new CDiv())->addClass('sw-s2-hl'));
            $in->addItem((new CDiv())->addClass('sw-s2-socket sw-c-' . $s . $spd_cls_of($port)));
            for ($pin = 0; $pin < 8; $pin++) {
                $p = (new CDiv())->addClass('sw-s2-pin');
                $p->setAttribute('style', 'left:' . (21 + $pin * 8.25) . '%;');
                $in->addItem($p);
            }
            $body->addItem($in);
            $shape->addItem($body);
            $cell->addItem($shape);

            // RX/TX utilization bar (gray ports stay empty)
            $util_rx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct'] ?? 0.0) / 10));
            $util_tx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct_out'] ?? 0.0) / 10));
            $util_bar  = (new CDiv())->addClass('sw-ub');
            $util_bar->addItem((new CDiv())->addClass('sw-ubr sw-ubw' . $util_rx_w));
            $util_bar->addItem((new CDiv())->addClass('sw-ubt sw-ubw' . $util_tx_w));
            $cell->addItem($util_bar);

            $cell->addItem((new CDiv($label))->addClass('sw-sf-label sw-num sw-num-' . $s));
            if ($port !== []) {
                $alias = (string) ($aliases[$pos] ?? '');
                if (method_exists($cell, 'setHint')) {
                    $cell->setHint($make_tip($pos, $port, $alias), '', false);
                }
                $itemid = (string) ($port['in_itemid'] ?? '');
        $outid  = (string) ($port['out_itemid'] ?? '');
                if ($itemid !== '') {
                    $cell->setAttribute('data-href', 'history.php?action=showgraph&itemids[]=' . $itemid . ($outid !== '' ? '&itemids[]=' . $outid : ''));
                }
            }
            $row->addItem($cell);
        }
        $wrap->addItem($row);

        return $wrap;
    };

    // ── Sundray / 信锐 AC panel (vendor = 信锐) — pure CSS faceplate ─────────
    // Royal-blue chassis + matte black upper band, diamond pinwheel roundel +
    // SUNDRAY wordmark, green diagonal stripe + model tag, physical-port jack
    // bay and a right-hand vent grille. Only the device's REAL ports render:
    // eth0 is the management jack (MGMT), eth1..ethN follow in numeric order;
    // virtual ifaces (vlanif/loopback/…) never reach the faceplate, and models
    // with a different naming scheme fall back to all discovered ports. Port
    // cells reuse the switch layout's style-2 RJ45 exactly like the Sangfor.
        $make_sundray_panel = static function(array $ports, array $aliases) use ($t, $sfx, $make_tip, $summary, $spd_cls_of): CDiv {
        $wrap = (new CDiv())->addClass('sw-sundray');

        foreach (['tl', 'tr', 'bl', 'br'] as $sc) {
            $wrap->addItem((new CDiv())->addClass('sw-sf-screw ' . $sc));
        }

        $brand = (new CDiv())->addClass('sw-sd-brand');
        $lockup = (new CDiv())->addClass('sw-sd-lockup');
        $lockup->addItem((new CDiv())->addClass('sw-sd-mark'));
        $lockup->addItem((new CDiv('SUNDRAY'))->addClass('sw-sd-word'));

        $sd_model = trim((string) ($summary['model'] ?? ''));
        if ($sd_model !== '') {
            $tag = (new CDiv())->addClass('sw-sd-tag');
            $tag->addItem((new CDiv())->addClass('stripe'));
            $plate = (new CDiv())->addClass('plate');
            $plate->addItem((new CDiv($sd_model))->addClass('txt'));
            $tag->addItem($plate);
            $lockup->addItem($tag);
        }
        $brand->addItem($lockup);
        $wrap->addItem($brand);

        $wrap->addItem((new CDiv())->addClass('sw-sf-div'));

        $sd_short = static function(string $iface): string {
            $u = strtoupper($iface);
            return strlen($u) <= 8 ? $u : substr($u, 0, 8);
        };

        // Physical jacks only: eth0 is the management port (MGMT), eth1..N
        // follow in trailing-number order; vlanif/loopback/pcapif/sit/tunnel
        // and every other virtual iface never reach the faceplate. Models
        // with a different port naming fall back to non-logical ports.
        $phys = [];
        foreach ($ports as $pos => $p) {
            $iface = (string) ($p['iface_name'] ?? '');
            if (preg_match('/^eth\d+$/', strtolower($iface))) {
                $phys[(int) $pos] = $iface;
            }
        }
        if ($phys === []) {
            foreach ($ports as $pos => $p) {
                $iface = (string) ($p['iface_name'] ?? '');
                if ($iface !== '' && !preg_match('/^(vlanif|loopback|pcapif|sit\d|tunnel|lo\d)/i', $iface)) {
                    $phys[(int) $pos] = $iface;
                }
            }
        }

        $mgmt_pos = null;
        $data = [];
        foreach ($phys as $pos => $iface) {
            $low = strtolower($iface);
            if ($low === 'eth0' || strpos($low, 'manage') !== false || strpos($low, 'mgmt') !== false) {
                $mgmt_pos = (int) $pos;
                continue;
            }
            $n = (preg_match('/(\d+)\s*$/', $iface, $m)) ? (int) $m[1] : (int) $pos;
            $data[] = ['num' => $n, 'pos' => (int) $pos];
        }
        usort($data, static fn(array $a, array $b): int => $a['num'] <=> $b['num']);

        $ordered = [];
        if ($mgmt_pos !== null) {
            $ordered[] = ['label' => 'MGMT', 'pos' => $mgmt_pos];
        }
        foreach ($data as $d) {
            $ordered[] = ['label' => $sd_short((string) $phys[$d['pos']]), 'pos' => $d['pos']];
        }

        $row = (new CDiv())->addClass('sw-sd-bay');
        foreach ($ordered as $item) {
            $pos   = $item['pos'];
            $port  = $ports[$pos] ?? [];
            $state = ($port !== []) ? (string) ($port['state'] ?? 'gray') : 'gray';
            $s     = $sfx($state);
            $cell  = (new CDiv())->addClass('sw-sf-port');

            $shape = (new CDiv())->addClass('sw-shape sw-shape-rj sw-s2');
            $body  = (new CDiv())->addClass('sw-body sw-body-rj');
            $in    = (new CDiv())->addClass('sw-s2-in');
            $in->addItem((new CDiv())->addClass('sw-s2-hl'));
            $in->addItem((new CDiv())->addClass('sw-s2-socket sw-c-' . $s . $spd_cls_of($port)));
            for ($pin = 0; $pin < 8; $pin++) {
                $p = (new CDiv())->addClass('sw-s2-pin');
                $p->setAttribute('style', 'left:' . (21 + $pin * 8.25) . '%;');
                $in->addItem($p);
            }
            $body->addItem($in);
            $shape->addItem($body);
            $cell->addItem($shape);

            $util_rx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct'] ?? 0.0) / 10));
            $util_tx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct_out'] ?? 0.0) / 10));
            $util_bar  = (new CDiv())->addClass('sw-ub');
            $util_bar->addItem((new CDiv())->addClass('sw-ubr sw-ubw' . $util_rx_w));
            $util_bar->addItem((new CDiv())->addClass('sw-ubt sw-ubw' . $util_tx_w));
            $cell->addItem($util_bar);

            $cell->addItem((new CDiv($item['label']))->addClass('sw-sf-label sw-num sw-num-' . $s));
            if ($port !== []) {
                $alias = (string) ($aliases[$pos] ?? '');
                if (method_exists($cell, 'setHint')) {
                    $cell->setHint($make_tip($pos, $port, $alias), '', false);
                }
                $itemid = (string) ($port['in_itemid'] ?? '');
        $outid  = (string) ($port['out_itemid'] ?? '');
                if ($itemid !== '') {
                    $cell->setAttribute('data-href', 'history.php?action=showgraph&itemids[]=' . $itemid . ($outid !== '' ? '&itemids[]=' . $outid : ''));
                }
            }
            $row->addItem($cell);
        }
        $wrap->addItem($row);

        $wrap->addItem((new CDiv())->addClass('sw-sd-vent'));

        return $wrap;
    };

    // ── Qianxin / 奇安信 NGFW panel (vendor = 奇安信) — pure CSS faceplate ──
    // Deep-blue chassis with the official "data tiger-tally" logo (SVG vector
    // traced from the official brand artwork — no image files) + QIANXIN
    // wordmark. Only the device's REAL physical ports render: a manage/mgmt
    // port shows as MANAGE, the rest follow in numeric order; virtual ifaces
    // (vlanif/loopback/tunnel/…) never reach the faceplate. Port cells reuse
    // the same style-2 RJ45 jack as the Sangfor/Sundray panels.
    $make_qianxin_panel = static function(array $ports, array $aliases) use ($t, $sfx, $make_tip, $summary, $spd_cls_of): CDiv {
        $wrap = (new CDiv())->addClass('sw-qianxin');

        foreach (['tl', 'tr', 'bl', 'br'] as $sc) {
            $wrap->addItem((new CDiv())->addClass('sw-sf-screw ' . $sc));
        }

        // Brand column — official tiger-tally SVG + QIANXIN lockup + model tag
        $brand = (new CDiv())->addClass('sw-qx-brand');
        $logo  = (new CDiv())->addClass('sw-qx-logo');

        // Tiger-tally silhouette traced from the official brand image (105 pts)
        $tiger_d = 'M0,57L9,105L25,131L29,163L40,169L84,166L110,175L124,187L153,277L185,325L185,331L175,337L133,339L112,345L100,361L99,388L306,388L321,378L324,343L331,344L342,375L373,376L371,310L350,315L348,298L371,287L392,288L394,376L441,376L473,336L493,328L524,325L512,295L512,286L519,285L529,312L552,333L552,339L490,344L476,362L475,388L616,388L667,334L691,317L701,318L733,343L769,358L802,364L837,362L862,352L883,336L905,297L908,267L900,238L883,217L855,202L819,204L802,223L804,237L810,243L843,241L858,254L859,273L854,287L845,297L827,305L799,303L769,286L753,266L725,212L691,169L686,169L690,212L702,214L702,226L660,226L659,213L673,211L668,160L652,159L654,141L612,127L572,128L462,153L411,157L409,253L393,268L365,269L349,257L344,242L345,175L350,154L308,138L306,168L300,182L285,190L263,185L257,167L267,105L151,19L148,0L128,2L107,15L56,19L45,35Z';
        $svg = (new CTag('svg', false))
            ->setAttribute('viewBox', '0 0 909 389')
            ->setAttribute('width', '104')
            ->setAttribute('height', '44')
            ->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $svg->addItem((new CTag('path', true))
            ->setAttribute('d', $tiger_d)
            ->setAttribute('fill', '#f5b81a'));
        // Binary inscriptions (1101 / 01 / 1001 = Q/A/X Morse, per the brand mark)
        $svg->addItem((new CTag('text', false, '1101'))
            ->setAttribute('x', '690')->setAttribute('y', '190')
            ->setAttribute('font-size', '26')->setAttribute('fill', '#0c2450')
            ->setAttribute('font-family', 'monospace')->setAttribute('font-weight', '700')
            ->setAttribute('opacity', '.9'));
        $svg->addItem((new CTag('text', false, '01'))
            ->setAttribute('x', '440')->setAttribute('y', '250')
            ->setAttribute('font-size', '22')->setAttribute('fill', '#0c2450')
            ->setAttribute('font-family', 'monospace')->setAttribute('font-weight', '700')
            ->setAttribute('opacity', '.9'));
        $svg->addItem((new CTag('text', false, '1001'))
            ->setAttribute('x', '250')->setAttribute('y', '200')
            ->setAttribute('font-size', '26')->setAttribute('fill', '#0c2450')
            ->setAttribute('font-family', 'monospace')->setAttribute('font-weight', '700')
            ->setAttribute('opacity', '.9'));
        $logo->addItem($svg);
        $brand->addItem($logo);
        $brand->addItem((new CDiv('奇安信'))->addClass('sw-qx-name'));
        $brand->addItem((new CDiv('QIANXIN'))->addClass('sw-qx-sub'));
        $brand->addItem((new CDiv('智慧防火墙 · NGFW'))->addClass('sw-qx-tag'));
        $wrap->addItem($brand);

        $wrap->addItem((new CDiv())->addClass('sw-sf-div'));

        // Physical jacks only: manage/mgmt/eth0 → MANAGE; GE/GigabitEthernet/
        // eth data ports follow in trailing-number order. Virtual ifaces
        // (vlanif/loopback/pcapif/sit/tunnel) never reach the faceplate;
        // models with a different naming scheme fall back to non-logical ports.
        $phys = [];
        foreach ($ports as $pos => $p) {
            $iface = (string) ($p['iface_name'] ?? '');
            if (preg_match('/^(eth\d+|ge\s*\d*\s*\/\s*\d+|gi\s*\d*\s*\/\s*\d+|gigabitethernet)/i', $iface)) {
                $phys[(int) $pos] = $iface;
            }
        }
        if ($phys === []) {
            foreach ($ports as $pos => $p) {
                $iface = (string) ($p['iface_name'] ?? '');
                if ($iface !== '' && !preg_match('/^(vlanif|loopback|pcapif|sit\d|tunnel|lo\d)/i', $iface)) {
                    $phys[(int) $pos] = $iface;
                }
            }
        }

        $mgmt_pos = null;
        $data = [];
        foreach ($phys as $pos => $iface) {
            $low = strtolower($iface);
            if ($low === 'eth0' || strpos($low, 'manage') !== false || strpos($low, 'mgmt') !== false) {
                $mgmt_pos = (int) $pos;
                continue;
            }
            // GE0/1 → 1 ; GigabitEthernet0/1 → 1 ; eth1 → 1 ; fallback = position
            $n = 0;
            if (preg_match('/(?:ge|gi)\s*(\d+)\s*\/\s*(\d+)/i', $iface, $m)) {
                $n = (int) $m[2];
            } elseif (preg_match('/(\d+)\s*$/', $iface, $m)) {
                $n = (int) $m[1];
            } else {
                $n = (int) $pos;
            }
            $data[] = ['num' => $n, 'pos' => (int) $pos, 'iface' => $iface];
        }
        usort($data, static fn(array $a, array $b): int => $a['num'] <=> $b['num']);

        $ordered = [];
        if ($mgmt_pos !== null) {
            $ordered[] = ['label' => 'MANAGE', 'pos' => $mgmt_pos];
        }
        foreach ($data as $d) {
            // Normalize the label: GE0/1 stays GE0/1, GigabitEthernet0/1 → GE0/1
            $lb = (preg_match('/^(?:ge|gi)\s*(\d+)\s*\/\s*(\d+)/i', $d['iface'], $m))
                ? 'GE' . $m[1] . '/' . $m[2]
                : strtoupper((string) $d['iface']);
            $ordered[] = ['label' => $lb, 'pos' => $d['pos']];
        }

        $row = (new CDiv())->addClass('sw-sf-row');
        foreach ($ordered as $item) {
            $label = $item['label'];
            $pos   = $item['pos'];
            $port  = $ports[$pos] ?? [];
            $state = ($port !== []) ? (string) ($port['state'] ?? 'z') : 'z';
            $s     = $sfx($state);
            $cell  = (new CDiv())->addClass('sw-sf-port');

            // Style-2 RJ45 (same classes as the switch layout): stepped metal
            // shell + state-colored socket with 8 gold pins
            $shape = (new CDiv())->addClass('sw-shape sw-shape-rj sw-s2');
            $body  = (new CDiv())->addClass('sw-body sw-body-rj');
            $in    = (new CDiv())->addClass('sw-s2-in');
            $in->addItem((new CDiv())->addClass('sw-s2-hl'));
            $in->addItem((new CDiv())->addClass('sw-s2-socket sw-c-' . $s . $spd_cls_of($port)));
            for ($pin = 0; $pin < 8; $pin++) {
                $p = (new CDiv())->addClass('sw-s2-pin');
                $p->setAttribute('style', 'left:' . (21 + $pin * 8.25) . '%;');
                $in->addItem($p);
            }
            $body->addItem($in);
            $shape->addItem($body);
            $cell->addItem($shape);

            // RX/TX utilization bar (gray ports stay empty)
            $util_rx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct'] ?? 0.0) / 10));
            $util_tx_w = ($state === 'gray') ? 0 : min(10, (int) round((float) ($port['util_pct_out'] ?? 0.0) / 10));
            $util_bar  = (new CDiv())->addClass('sw-ub');
            $util_bar->addItem((new CDiv())->addClass('sw-ubr sw-ubw' . $util_rx_w));
            $util_bar->addItem((new CDiv())->addClass('sw-ubt sw-ubw' . $util_tx_w));
            $cell->addItem($util_bar);

            $cell->addItem((new CDiv($label))->addClass('sw-sf-label sw-num sw-num-' . $s));
            if ($port !== []) {
                $alias = (string) ($aliases[$pos] ?? '');
                if (method_exists($cell, 'setHint')) {
                    $cell->setHint($make_tip($pos, $port, $alias), '', false);
                }
                $itemid = (string) ($port['in_itemid'] ?? '');
        $outid  = (string) ($port['out_itemid'] ?? '');
                if ($itemid !== '') {
                    $cell->setAttribute('data-href', 'history.php?action=showgraph&itemids[]=' . $itemid . ($outid !== '' ? '&itemids[]=' . $outid : ''));
                }
            }
            $row->addItem($cell);
        }
        $wrap->addItem($row);

        return $wrap;
    };

    // ── Port area — grouped by stack member (auto-detect) ─────────────────────
    // "GigabitEthernet2/0/3" → member 2. A single member renders exactly as
    // before (RJ45 block + SFP block); multiple members render one labelled
    // panel per member, each restarting numbering and the RJ45/SFP split.
    $member_groups = [];   // member => [global pos, ...] in display order
    foreach ($ports as $gpos => $p) {
        $member_groups[(int) ($p['member'] ?? 0)][] = (int) $gpos;
    }
    ksort($member_groups);
    // Stacked = two or more real member numbers (>= 1). Ports without member
    // info (member 0 — VLANs, mgmt, 2-level names) never count as a stack.
    $stacked = count(array_filter(array_keys($member_groups), static fn($m): bool => $m > 0)) > 1;

    // Split one member's ports into copper / fiber / mgmt maps of global pos => display num
    $split_member = static function(array $glist) use ($ports): array {
        $rj = []; $sfp = []; $mgmt = [];
        foreach ($glist as $gpos) {
            $dnum = (int) ($ports[$gpos]['port_num'] ?? $gpos);
            $kind = (string) ($ports[$gpos]['port_kind'] ?? '');
            if ($kind === 'mgmt')                                   $mgmt[$gpos] = $dnum;
            elseif ($kind === 'fiber' || !empty($ports[$gpos]['is_sfp'])) $sfp[$gpos]  = $dnum;
            else                                                   $rj[$gpos]   = $dnum;
        }
        return [$rj, $sfp, $mgmt];
    };

    // "Back" RJ45 position: render the SFP block first so the panel follows
    // numeric port order (SFP 1..k, then RJ45 k+1..N)
    $rj45_back = ((int) ($fields['rj45_pos'] ?? 0) === 1);
    $block_order = $rj45_back
        ? [[true, 'sfp'], [false, 'rj']]
        : [[false, 'rj'], [true, 'sfp']];

    $port_area = (new CDiv())->addClass('sw-port-area');
    $mgmt_side = (new CDiv())->addClass('sw-mgmt-side');
    $mgmt_any  = false;

    if (!$stacked) {
        // Flat layout — merge every member group back in global port order
        $all = [];
        foreach ($member_groups as $glist) {
            $all = array_merge($all, $glist);
        }
        [$rj_map, $sfp_map, $mgmt_map] = $split_member($all);
        foreach ($block_order as [$is_sfp, $key]) {
            $map = ($key === 'rj') ? $rj_map : $sfp_map;
            if ($map !== []) $port_area->addItem($build_block($map, $is_sfp));
        }
        if ($mgmt_map !== []) { $mgmt_side->addItem($build_mgmt($mgmt_map)); $mgmt_any = true; }
    } else {
        $port_area->addClass('sw-stacked');
        foreach ($member_groups as $m => $glist) {
            [$rj_map, $sfp_map, $mgmt_map] = $split_member($glist);
            if ($rj_map === [] && $sfp_map === [] && $mgmt_map === []) continue;

            // Per-member stats for the label row (aiops style)
            $m_up = 0; $m_dn = 0;
            foreach ($glist as $gpos) {
                (($ports[$gpos]['status'] ?? '') === 'down') ? $m_dn++ : $m_up++;
            }

            $m_hdr = (new CDiv())->addClass('sw-member-hdr');
            $m_hdr->addItem((new CDiv($t('Member') . ' ' . $m))->addClass('sw-member-name'));
            $m_hdr->addItem((new CDiv($t('up') . ' ' . $m_up . ' / ' . $t('dn') . ' ' . $m_dn . ' / ' . $t('total') . ' ' . count($glist)))->addClass('sw-member-stats'));

            $m_area = (new CDiv())->addClass('sw-port-area');
            foreach ($block_order as [$is_sfp, $key]) {
                $map = ($key === 'rj') ? $rj_map : $sfp_map;
                if ($map !== []) $m_area->addItem($build_block($map, $is_sfp));
            }
            if ($mgmt_map !== []) { $mgmt_side->addItem($build_mgmt($mgmt_map)); $mgmt_any = true; }

            $m_sec = (new CDiv())->addClass('sw-member-sec');
            $m_sec->addItem($m_hdr);
            $m_sec->addItem($m_area);
            $port_area->addItem($m_sec);
        }
    }

    // Chassis frame: data ports on the left, management ports as a right column.
    // Sangfor hosts render the real front-panel image instead of the classic blocks.
    if ($is_sangfor) {
        $frame = (new CDiv())->addClass('sw-frame sw-frame-img');
        $frame->addItem($make_sangfor_panel($ports, $port_aliases));
    } elseif ($is_sundray) {
        $frame = (new CDiv())->addClass('sw-frame sw-frame-img');
        $frame->addItem($make_sundray_panel($ports, $port_aliases));
    } elseif ($is_qianxin) {
        $frame = (new CDiv())->addClass('sw-frame sw-frame-img');
        $frame->addItem($make_qianxin_panel($ports, $port_aliases));
    } else {
        $frame = (new CDiv())->addClass('sw-frame');
        $frame->addItem($port_area);
        if ($mgmt_any) $frame->addItem($mgmt_side);
    }

    $chassis->addItem($hdr);
    if ((bool)(int) ($fields['show_summary'] ?? 1)) {
        $chassis->addItem($build_sumbar($ports, $summary));
    }
    $chassis->addItem($frame);

    $outer->addItem($chassis);
  } // foreach hosts
}

(new CWidgetView($data))->addItem(new CTag('style', true, $css))->addItem($outer)->show();
