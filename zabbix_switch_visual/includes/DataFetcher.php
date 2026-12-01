<?php declare(strict_types=1);

namespace Modules\SwitchVisual\Includes;

class DataFetcher {

    private array $config;

    /** itemid → iface, populated by fetchPorts() for sparkline use */
    private array $in_itemid_map  = [];   // itemid(string) → iface
    private array $out_itemid_map = [];   // itemid(string) → iface
    /** iface → value_type for history API */
    private array $in_value_type  = [];   // iface → int
    private array $out_value_type = [];   // iface → int
        /** iface → port position */
    private array $iface_to_pos   = [];

    /** Full host item list (with tags + preprocessing), cached by detect() */
    private array $all_items      = [];
    /** Auto-detection results: vendor, model, identity, port-index meta */
    private array $detected       = [];
    private bool  $detected_done  = false;
    /**
     * itemid → true when the item value is already a per-second rate
     * (ZBX_PREPROC_DELTA_SPEED = 10). Only those may be compared against the
     * errors/second thresholds — many switch templates leave ifInErrors /
     * ifOutErrors as raw cumulative counters, and feeding a counter into a
     * rate threshold marks every port red.
     */
    private array $rate_items     = [];
    /** itemid → last history value, cached per request (lastvalue backstop) */
    private array $history_cache  = [];

    public function __construct(array $config) {
        $this->config = $config;
    }

    public function fetchAll(): array {
        // Auto-detect item patterns, units, vendor and summary keys up front —
        // fills the config so every later step works without manual entry.
        $this->detect();

        $ports        = $this->fetchPorts();
        $port_aliases = $this->fetchAliases();
        $summary      = $this->fetchSummary();

        // Approximate "down since" for down ports (exact time is overridden
        // below by the problem start when the port has an active trigger).
        $this->fillDownSince($ports);

        // Attach per-port combined RX+TX sparklines and compute global aggregate
        $sparks = $this->fetchSparklines();
        foreach ($sparks['per_port'] as $iface => $spark_url) {
            $pos = $this->iface_to_pos[$iface] ?? null;
            if ($pos !== null && isset($ports[$pos])) {
                $ports[$pos]['sparkline'] = (string) $spark_url;
            }
        }
        $global_sparkline = (string) ($sparks['global'] ?? '');
        $peak_rx_raw      = (float)  ($sparks['global_peak_rx'] ?? 0.0);
        $peak_tx_raw      = (float)  ($sparks['global_peak_tx'] ?? 0.0);
        $global_peak_rx   = $peak_rx_raw > 0.0 ? self::fmtBwShort($peak_rx_raw * 8) . 'bps' : '';
        $global_peak_tx   = $peak_tx_raw > 0.0 ? self::fmtBwShort($peak_tx_raw * 8) . 'bps' : '';

        // Mark ports with active Zabbix triggers — colour by trigger severity,
        // NOT a blanket red: an Average-severity utilization alert must not
        // paint an online, healthy-link port as "故障".
        //   priority >= 4 (High / Disaster)      → red   (故障)
        //   priority 2-3 (Warning / Average)     → amber (告警)
        //   priority 0-1 (Not classified / Info) → colour unchanged
        // A link-down port keeps gray — the "Down for" row already tells that
        // story, and red would erase the offline state.
        foreach ($this->fetchTriggers() as $iface => $trig) {
            $pos = $this->iface_to_pos[$iface] ?? null;
            if ($pos === null || !isset($ports[$pos])) continue;

            $pri = (int) ($trig['priority'] ?? 0);
            $ports[$pos]['has_active_trigger'] = true;
            $ports[$pos]['trigger_desc']       = $trig['desc'];
            $ports[$pos]['trigger_priority']   = $pri;

            $cur = (string) ($ports[$pos]['state'] ?? 'green');
            if ($cur !== 'gray') {
                $new = ($pri >= 4) ? 'red' : (($pri >= 2) ? 'amber' : '');
                // Only escalate; never downgrade an already-red port to amber.
                if ($new !== '' && ($new === 'red' || $cur === 'green')) {
                    $ports[$pos]['state'] = $new;
                }
            }

            // Problem start (problem.clock).  Kept SEPARATE from
            // last_change: an active problem does NOT mean the link is
            // down — e.g. "bandwidth utilization > 90%" fires while the
            // port is perfectly up.  last_change is reserved for the
            // link-down flip time ("Down for"); the tooltip shows
            // problem_since as "Problem for" only when the link is up.
            if (!empty($trig['clock'])) {
                $ports[$pos]['problem_since'] = (int) $trig['clock'];
            }
        }

        return [
            'ports'            => $ports,
            'summary'          => $summary,
            'port_aliases'     => $port_aliases,
            'global_sparkline' => $global_sparkline,
            'global_peak_rx'   => $global_peak_rx,
            'global_peak_tx'   => $global_peak_tx,
        ];
    }

    // ── Ports ──────────────────────────────────────────────────────────────────

    private function fetchPorts(): array {
        $auto = (bool)(int)($this->config['auto_detect_ports'] ?? 1);
        return $auto ? $this->fetchPortsAuto() : $this->fetchPortsManual();
    }

    private function fetchPortsManual(): array {
        $hostid    = (string) ($this->config['hostid']      ?? '');
        $bw_bits   = (bool)   ($this->config['bw_bits']    ?? false); // true = items deliver bits/sec, not bytes/sec
        $num_ports = (int)    ($this->config['num_ports']   ?? 24);
        $num_sfp   = (int)    ($this->config['num_sfp']     ?? 2);
        $total     = $num_ports + $num_sfp;
        $in_pat    = (string) ($this->config['bw_in_pattern']   ?? 'ifInOctets[*]');
        $out_pat   = (string) ($this->config['bw_out_pattern']  ?? 'ifOutOctets[*]');
        $stat_pat  = (string) ($this->config['status_pattern']  ?? 'ifOperStatus[*]');
        $spd_pat   = (string) ($this->config['speed_pattern']   ?? 'ifHighSpeed[*]');
        $err_in_pat  = trim((string) ($this->config['err_in_pattern']  ?? 'ifInErrors[*]'));
        $err_out_pat = trim((string) ($this->config['err_out_pattern'] ?? 'ifOutErrors[*]'));
        $poe_pat     = trim((string) ($this->config['poe_pattern']        ?? ''));
        $poe_pwr_pat = trim((string) ($this->config['poe_pwr_pattern']    ?? ''));
        $duplex_pat  = trim((string) ($this->config['duplex_pattern']     ?? ''));
        $sfp_rx_pat  = trim((string) ($this->config['sfp_rx_pwr_pattern'] ?? ''));
        $sfp_tx_pat  = trim((string) ($this->config['sfp_tx_pwr_pattern'] ?? ''));

        if ($hostid === '' || strpos($in_pat, '*') === false) return [];

        try {
            $in_items = \API::Item()->get([
                'output'                 => ['itemid', 'key_', 'lastvalue', 'value_type'],
                'hostids'                => [$hostid],
                'search'                 => ['key_' => $in_pat],
                'searchWildcardsEnabled' => true,
                'webitems'               => true,
            ]);
        } catch (\Throwable $e) { return []; }

        if (!is_array($in_items) || $in_items === []) return [];

        $by_iface = [];
        foreach ($in_items as $item) {
            $iface = self::matchWildcard($in_pat, (string) $item['key_']);
            if ($iface === null) continue;
            $by_iface[$iface] = [
                'bw_in'      => (float) $item['lastvalue'] / ($bw_bits ? 8.0 : 1.0),
                'bw_in_key'  => (string) $item['key_'],
                'in_itemid'  => (string) $item['itemid'],
                'in_vtype'   => (int)    $item['value_type'],
            ];
        }

        $auto_detect = (bool)(int)($this->config['auto_detect_ports'] ?? 0);

        // Auto-detect: drop excluded interfaces (VLANs, aggregates, mgmt, ...)
        if ($auto_detect) {
            $by_iface = array_filter($by_iface, fn($v, $k): bool => !$this->isExcluded((string) $k), ARRAY_FILTER_USE_BOTH);
        }

        if ($by_iface === []) return [];

        ksort($by_iface, SORT_NATURAL);

        $port_index_start = max(1, (int) ($this->config['port_index_start'] ?? 1));
        $ifaces      = [];
        $pos_member  = [];   // global pos → stack member (0 = none/standalone)
        $pos_local   = [];   // global pos → port position within its member

        // The SNMP offset (port_index_start) maps absolute ifIndex values to
        // panel positions — it only makes sense for numeric interfaces in
        // manual mode. Auto-detect always uses member-based ordering; when no
        // numeric ifIndex matches the offset, fall back to sequential ordering
        // instead of silently rendering an empty / all-gray panel.
        $use_index_map = ($port_index_start > 1 && !$auto_detect);

        if ($use_index_map) {
            // Map by absolute SNMP index: iface 4096 with start=4096 → port 1
            foreach (array_keys($by_iface) as $iface) {
                $iface = (string) $iface;
                $clean = self::cleanIface($iface);
                if (!ctype_digit($clean)) continue;
                $pos = (int) $clean - $port_index_start + 1;
                // Manual mode: clamp to the configured total
                if ($pos >= 1 && $pos <= $total) {
                    $this->iface_to_pos[$iface] = $pos;
                    $ifaces[] = $iface;
                }
            }
            // Offset produced no matches (named interfaces) — fall back to the
            // sequential ordering below instead of an empty panel.
            if ($ifaces === []) {
                $use_index_map = false;
            }
        }

        if (!$use_index_map) {
            // Default: sequential — first N sorted ifaces map to ports 1..N
            if ($auto_detect) {
                // Stack members: "GigabitEthernet2/0/3" → member 2 (aiops rule).
                // Ports are grouped per member and sorted by physical port
                // number; members render as separate panels and the RJ45/SFP
                // split plus port numbering restart for every member. The
                // configured num_ports is the RJ45 count PER MEMBER —
                // everything beyond it is SFP; no SFP count needs configuring.
                $by_member = [];
                foreach (array_keys($by_iface) as $iface) {
                    $clean = self::cleanIface((string) $iface);
                    $by_member[self::stackMember($clean)][] = ['raw' => (string) $iface, 'num' => self::displayNum($clean, 0)];
                }
                ksort($by_member);

                // aiops rule: order each member's ports by the PHYSICAL port
                // number parsed from the interface name, never by the raw name
                // string — mixed type prefixes (GE/TE/XGE...), quotes and name
                // suffixes make natural name order differ from panel order.
                foreach ($by_member as $member => $rows) {
                    usort($rows, static fn(array $a, array $b): int =>
                        ($a['num'] <=> $b['num']) ?: strnatcmp($a['raw'], $b['raw']));
                    $by_member[$member] = array_column($rows, 'raw');
                }

                $gpos       = 0;
                foreach ($by_member as $member => $list) {
                    foreach ($list as $i => $iface) {
                        $gpos++;
                        $this->iface_to_pos[$iface]  = $gpos;
                        $pos_member[$gpos]           = (int) $member;
                        $pos_local[$gpos]            = $i + 1;
                        $ifaces[]                    = $iface;
                    }
                }
            } else {
                $ifaces = array_map('strval', array_slice(array_keys($by_iface), 0, $total));
                foreach ($ifaces as $idx => $iface) {
                    $this->iface_to_pos[$iface] = $idx + 1;
                }
            }
        }

        // Auto-detect: show every detected port (after exclusions) — the
        // RJ45/SFP split is positional per member, driven by num_ports only.
        if ($auto_detect && $ifaces !== []) {
            $total = max(array_map(fn($i) => $this->iface_to_pos[$i], $ifaces));
        }

        // RJ45 position: "front" (default) = first N ports of every member are
        // RJ45; "back" = last N are RJ45 and the SFP ports come first.
        $rj45_back = (($this->config['rj45_pos'] ?? 'front') === 'back');

        // Per-member port totals — required to split from the end ("back")
        $member_totals = [];
        foreach ($ifaces as $k => $iface) {
            $m = (int) ($pos_member[$k + 1] ?? 0);
            $member_totals[$m] = ($member_totals[$m] ?? 0) + 1;
        }

        // Fuzzy-fetch each configured wildcard pattern keyed by the matched
        // interface — supports plain LLD keys (ifOperStatus["GigabitEthernet1/0/4"])
        // as well as wrapped keys like net.if.status[ifOperStatus.4(GigabitEthernet1/0/4)].
        $pat_maps = [
            'out'     => $this->fetchPatternMap($out_pat,     $ifaces),
            'stat'    => $this->fetchPatternMap($stat_pat,    $ifaces),
            'spd'     => $this->fetchPatternMap($spd_pat,     $ifaces),
            'err_in'  => $this->fetchPatternMap($err_in_pat,  $ifaces),
            'err_out' => $this->fetchPatternMap($err_out_pat, $ifaces),
            'poe'     => $this->fetchPatternMap($poe_pat,     $ifaces),
            'poe_pwr' => $this->fetchPatternMap($poe_pwr_pat, $ifaces),
            'duplex'  => $this->fetchPatternMap($duplex_pat,  $ifaces),
            'sfp_rx'  => $this->fetchPatternMap($sfp_rx_pat,  $ifaces),
            'sfp_tx'  => $this->fetchPatternMap($sfp_tx_pat,  $ifaces),
        ];

        $ports = [];
        foreach ($ifaces as $idx => $iface) {
            $pos       = $idx + 1;
            $member    = $pos_member[$pos] ?? 0;
            $local     = $pos_local[$pos]  ?? $pos;
            $out_item  = $pat_maps['out'][$iface]     ?? null;
            $stat_item = $pat_maps['stat'][$iface]    ?? null;
            $spd_item  = $pat_maps['spd'][$iface]     ?? null;
            $err_in_i  = $pat_maps['err_in'][$iface]  ?? null;
            $err_out_i = $pat_maps['err_out'][$iface] ?? null;
            $poe_item  = $pat_maps['poe'][$iface]     ?? null;
            $poe_pwr_i = $pat_maps['poe_pwr'][$iface] ?? null;
            $duplex_i  = $pat_maps['duplex'][$iface]  ?? null;
            $sfprx_i   = $pat_maps['sfp_rx'][$iface]  ?? null;
            $sfptx_i   = $pat_maps['sfp_tx'][$iface]  ?? null;

            $status_raw       = $stat_item['value'] ?? null;
            $status           = ($status_raw === null) ? 'up' : (((string) $status_raw === '1') ? 'up' : 'down');
            $speed_negotiated = ($spd_item !== null) ? (int) $spd_item['value'] : 0;
            $bw_out           = ($out_item !== null) ? (float) $out_item['value'] / ($bw_bits ? 8.0 : 1.0) : 0.0;

            // errors/sec (delta-speed items only) + cumulative error total of
            // raw counters (informational, never used for the port state).
            [$error_rate, $error_total] = $this->errorValues($err_in_i, $err_out_i);
            // lastclock is only the last data collection time — it is NOT the
            // moment the port went down.  "Down for" is filled from the active
            // problem start in fetchTriggers(); 0 = unknown → not displayed.
            $last_seen   = (int) ($stat_item['lastclock'] ?? 0);
            $last_change = 0;

            $poe_status  = ($poe_item  !== null) ? (int)   $poe_item['value']  : 0;
            // poe_power_mw: milliwatts per port (RFC 3621 pethPsePortPowerConsumption); null = item not configured
            $poe_power_mw = ($poe_pwr_i !== null) ? (int)   $poe_pwr_i['value'] : null;
            $duplex_val  = ($duplex_i  !== null) ? (int)   $duplex_i['value']  : 0;
            $sfp_rx_pwr  = ($sfprx_i   !== null) ? (float) $sfprx_i['value']  : null;
            $sfp_tx_pwr  = ($sfptx_i   !== null) ? (float) $sfptx_i['value']  : null;

            // Store in/out itemids for sparkline fetching
            $in_itemid = $by_iface[$iface]['in_itemid'];
            $in_vtype  = $by_iface[$iface]['in_vtype'];
            $this->in_itemid_map[$in_itemid]  = $iface;
            $this->in_value_type[$iface]       = $in_vtype;

            if ($out_item !== null) {
                $this->out_itemid_map[$out_item['itemid']] = $iface;
                $this->out_value_type[$iface]              = (int) $out_item['value_type'];
            }

            $clean = self::cleanIface($iface);
            $raw = [
                // Display name without surrounding quotes (item keys are often
                // quoted, e.g. ifInOctets["Vlan-interface40 Interface"])
                'iface_name'         => $clean,
                'status'             => $status,
                'speed_negotiated'   => $speed_negotiated,
                'bw_in'              => $by_iface[$iface]['bw_in'],
                'bw_out'             => $bw_out,
                'bw_in_key'          => $by_iface[$iface]['bw_in_key'],
                'bw_out_key'         => ($out_item !== null) ? $out_item['key'] : '',
                'in_itemid'          => $in_itemid,
                'out_itemid'         => ($out_item !== null) ? (string) $out_item['itemid'] : '',
                'error_rate'         => $error_rate,
                'error_total'        => $error_total,
                'last_change'        => $last_change,
                'last_seen'          => $last_seen,
                'status_itemid'      => ($stat_item !== null) ? (string) $stat_item['itemid'] : '',
                'status_vtype'       => ($stat_item !== null) ? (int) $stat_item['value_type'] : 3,
                // Stack member info (auto-detect only): member 0 = standalone
                'member'             => $member,
                'pos_in_member'      => $local,
                // Physical port label from the interface name (aiops rule:
                // "GigabitEthernet1/0/5" displays as port 5)
                'port_num'           => $auto_detect ? self::displayNum($clean, $local) : $pos,
                // RJ45/SFP split per member: front = first N are RJ45 (default);
                // back = last N are RJ45, i.e. the first (total − N) are SFP
                'is_sfp'             => $rj45_back
                    ? ($local <= ($member_totals[$member] ?? 0) - $num_ports)
                    : ($local > $num_ports),
                'has_active_trigger' => false,
                'trigger_desc'       => '',
                'sparkline'          => '',
                'poe_delivering'     => ($poe_status === 3),
                'poe_power_mw'       => $poe_power_mw,
                'half_duplex'        => ($duplex_val === 2),
                'sfp_rx_pwr'         => $sfp_rx_pwr,
                'sfp_tx_pwr'         => $sfp_tx_pwr,
            ];
            $ports[$pos] = self::resolveState($raw, $this->config);
        }

        for ($i = 1; $i <= $total; $i++) {
            if (!isset($ports[$i])) {
                $ports[$i] = $this->emptyPort($i, $rj45_back ? ($i <= max(0, $total - $num_ports)) : ($i > $num_ports));
            }
        }
        ksort($ports);
        return $ports;
    }

    // ── Auto-detection ─────────────────────────────────────────────────────────

    /**
     * One item.get pulls every host item (with tags + preprocessing), then the
     * method auto-resolves traffic/status/speed patterns, the unit (bits vs
     * bytes), the vendor/model and all summary keys — no manual entry needed.
     */
    private function detect(): void {
        if ($this->detected_done) return;
        $this->detected_done = true;

        $hostid = trim((string) ($this->config['hostid'] ?? ''));
        if ($hostid === '') return;

        try {
            $this->all_items = \API::Item()->get([
                'output'              => ['itemid', 'key_', 'name', 'lastvalue', 'lastclock', 'value_type', 'units', 'status'],
                'hostids'             => [$hostid],
                'selectTags'          => 'extend',
                'selectPreprocessing' => 'extend',
                'webitems'            => true,
            ]);
        } catch (\Throwable $e) {
            $this->all_items = [];
        }
        if (!is_array($this->all_items)) $this->all_items = [];

        // Cache which items are already rate-preprocessed (see $rate_items).
        foreach ($this->all_items as $it) {
            foreach ((array) ($it['preprocessing'] ?? []) as $pp) {
                if ((int) ($pp['type'] ?? -1) === 10) {
                    $this->rate_items[(string) ($it['itemid'] ?? '')] = true;
                    break;
                }
            }
        }

        $auto = (bool)(int) ($this->config['auto_detect_ports'] ?? 1);

        // Resolve the active prefix for each role (first candidate with items).
        $in_pre  = $this->pickPrefix(['net.if.in[', 'ifInOctets[', 'ifHCInOctets[', 'if.in[']);
        $out_pre = $this->pickPrefix(['net.if.out[', 'ifOutOctets[', 'ifHCOutOctets[', 'if.out[']);
        $stat_pre = $this->pickPrefix(['net.if.status[', 'ifOperStatus[']);
        $spd_pre  = $this->pickPrefix(['net.if.speed[', 'ifHighSpeed[', 'ifSpeed[']);

        if ($auto) {
            if ($in_pre  !== '') $this->config['bw_in_pattern']  = $in_pre  . '*]';
            if ($out_pre !== '') $this->config['bw_out_pattern'] = $out_pre . '*]';
            if ($stat_pre !== '') $this->config['status_pattern'] = $stat_pre . '*]';
            if ($spd_pre  !== '') $this->config['speed_pattern']  = $spd_pre  . '*]';
        }

        // Unit: read preprocessing of the first traffic item.
        $bits = $this->detectBits($in_pre);
        if ($bits !== null) $this->config['bw_bits'] = $bits ? 1 : 0;

        // Vendor / model identity.
        $this->detectIdentity();

        // Summary keys (uptime/serial/CPU/memory/temp).
        $this->detectSummaryKeys($auto);

        // Fans: Huawei hwEntityFanState uses 1=normal, 2=abnormal.
        if ($auto) {
            $fan_pre = $this->pickPrefix(['sensor.fan.status[', 'sensor.fan[']);
            if ($fan_pre !== '') {
                $this->config['fan_pattern']   = $fan_pre . '*]';
                $this->config['fan_ok_value']  = 1;
            }
        }
    }

    /** First prefix in the priority list that at least one item key starts with. */
    private function pickPrefix(array $prefixes): string {
        foreach ($prefixes as $pre) {
            foreach ($this->all_items as $it) {
                if (strpos((string) $it['key_'], $pre) === 0) return $pre;
            }
        }
        return '';
    }

    /** Full key_ of the first item matching any candidate prefix. */
    private function firstFullKey(array $prefixes): string {
        $pre = $this->pickPrefix($prefixes);
        if ($pre === '') return '';
        foreach ($this->all_items as $it) {
            if (strpos((string) $it['key_'], $pre) === 0) return (string) $it['key_'];
        }
        return '';
    }

    /**
     * Decide whether traffic items deliver bits/sec:
     *  - CHANGE_PER_SECOND (10, ZBX_PREPROC_DELTA_SPEED) + MULTIPLIER (1) ×8 → bits/sec (true)
     *  - CHANGE_PER_SECOND without ×8                                       → bytes/sec (false)
     *  - units bps / bit*                                                   → bits/sec (true)
     *  - raw counter, no rate preprocessing                                 → null (keep configured value)
     *
     * Type codes come from ui/include/defines.inc.php:
     * 1 = MULTIPLIER, 9 = DELTA_VALUE (simple change), 10 = DELTA_SPEED
     * (change per second), 11 = XPATH, 12 = JSONPATH.
     */
    private function detectBits(string $in_pre): ?bool {
        if ($in_pre === '') return null;
        foreach ($this->all_items as $it) {
            if (strpos((string) $it['key_'], $in_pre) !== 0) continue;

            $cps = false; $mul8 = false;
            foreach ((array) ($it['preprocessing'] ?? []) as $pp) {
                $type = (int) ($pp['type'] ?? -1);
                if ($type === 10) $cps = true;
                if ($type === 1) {
                    // Zabbix 7.0 API exposes the multiplier as "params"
                    // (older versions used "parameters"); accept both, and
                    // tolerate the nested-array shape ["8"] as well.
                    $par = $pp['params'] ?? $pp['parameters'][0] ?? '';
                    if (is_array($par)) $par = $par[0] ?? '';
                    if (trim((string) $par) === '8') $mul8 = true;
                }
            }
            if ($cps) return $mul8;

            $units = strtolower(trim((string) ($it['units'] ?? '')));
            if ($units === 'bps' || strpos($units, 'bit') === 0) return true;
            return null;
        }
        return null;
    }

    /** Resolve vendor (enterprise number → name, text fallback) and model. */
    private function detectIdentity(): void {
        $objid = $this->itemValueByKeyPrefix('system.objectid[');
        $descr = $this->itemValueByKeyPrefix('system.descr[');

        $vendor = ''; $pen = '';
        // sysObjectID arrives either numeric ("1.3.6.1.4.1.35047.2.1") or with
        // the leading iso arc rendered symbolically ("iso.3.6.1.4.1.35047.2.1")
        // — accept both, the PEN is the number after the enterprises arc.
        // 信锐 AC units answer under the legacy Sangfor branch — the live walk
        // shows sysObjectID = 1.3.6.1.4.1.35047.2.12, so that exact sub-tree
        // keys 信锐 while every other 35047 arc stays 深信服.
        if ($objid !== '' && preg_match('/(?:^|\.)(?:1\.)?3\.6\.1\.4\.1\.(\d+)/', $objid, $m)) {
            $pen = $m[1];
            $vendor = preg_match('/3\.6\.1\.4\.1\.35047\.2\.12(?:\.|$)/', $objid)
                ? '信锐'
                : $this->vendorName($pen);
        }
        if ($vendor === '' && $descr !== '') {
            foreach ($this->vendorTextMap() as $needle => $name) {
                if (stripos($descr, $needle) !== false) { $vendor = $name; break; }
            }
        }

        // Model: explicit ENTITY-MIB item, else parse the model token from sysDescr.
        $model = trim($this->itemValueByKeyPrefix('system.hw.model['));
        if ($model === '') $model = $this->parseModel($descr);
        // Sangfor AC reports a multi-line key=value blob at the model OID; pull model= out.
        if ($model !== '' && preg_match('/model=(\S+)/', $model, $m)) $model = $m[1];

        $this->detected += [
            'vendor'     => $vendor,
            'vendor_pen' => $pen,
            'sysdescr'   => $descr,
            'model'      => $model,
        ];
    }

    /** IANA private-enterprise number → brand name. */
    private function vendorName(string $pen): string {
        return match ($pen) {
            '2011', '34978'        => '华为',
            '25506'               => '华三',
            '35047', '30732'      => '深信服',
            '32328'               => '奇安信',
            '9'                   => 'Cisco',
            '4881'                => '锐捷',
            '3902'                => '中兴',
            '2636'                => 'Juniper',
            '5651'                => '迈普',
            '17121'               => '神州数码',
            default               => '',
        };
    }

    /** sysDescr text needles → brand (used when the enterprise number is absent). */
    private function vendorTextMap(): array {
        return [
            'huawei' => '华为', 'quidway' => '华为',
            'h3c' => '华三', 'comware' => '华三',
            'sangfor' => '深信服', 'sinfor' => '深信服',
            'atrust' => '深信服', '深信服' => '深信服', '深信服科技' => '深信服',
            'ad-1000' => '深信服', 'ad-1800' => '深信服', 'ad-2000' => '深信服',
            'ad-3000' => '深信服', 'ad-4000' => '深信服', 'ad-6000' => '深信服',
            'qianxin' => '奇安信', 'qi-anxin' => '奇安信', 'qi anxin' => '奇安信',
            '网神' => '奇安信', 'leadsec' => '奇安信', 'skyeye' => '奇安信', 'tianqing' => '奇安信',
            'ruijie' => '锐捷',
            'cisco' => 'Cisco',
            'juniper' => 'Juniper', 'junos' => 'Juniper',
            'zte' => '中兴',
        ];
    }

    /** Pull a model token (AR2240 / S5700-28C-HI / USG… / CE…) out of sysDescr. */
    private function parseModel(string $descr): string {
        if ($descr === '') return '';
        if (preg_match('/\b((?:NAC-?\d+|SW-?\d+|AR|S\d{3,4}|CE|CX|USG|NSG|AC\d+|AF\d+|AD\d+|SFP)[A-Za-z0-9\-]*)/i', $descr, $m)) {
            return $m[1];
        }
        return '';
    }

    private function itemValueByKeyPrefix(string $pre): string {
        // Deterministic: when several items share the prefix, prefer the lowest
        // itemid (normally the primary SNMP interface) over DB row order.
        $candidates = [];
        foreach ($this->all_items as $it) {
            if (strpos((string) $it['key_'], $pre) === 0) $candidates[] = $it;
        }
        usort($candidates, static fn(array $a, array $b): int =>
              (int) ($a['itemid'] ?? 0) <=> (int) ($b['itemid'] ?? 0));
        foreach ($candidates as $it) {
            $val = trim((string) ($it['lastvalue'] ?? ''));
            // Zabbix 8.0: text items can have an empty API lastvalue while the
            // real value is already in history_str/history_text. Backstop it.
            if ($val === '') {
                $val = $this->historyFallback($it['itemid'] ?? '', $it['value_type'] ?? null);
            }
            if ($val !== '') return $val;
        }
        return '';
    }

    /**
     * Fetch the newest history value for one item when item.get.lastvalue is empty.
     * Zabbix 8 history.get requires an explicit "history" matching value_type;
     * without it the call silently returns an empty array. Cached per itemid +
     * value_type so the same lookup never repeats inside one request.
     */
    private function historyFallback($itemid, $valueType = null): string {
        $itemid = (string) $itemid;
        if ($itemid === '' || $itemid === '0') return '';
        $cache_key = $itemid . '|' . ($valueType === null ? 'auto' : (string) (int) $valueType);
        if (array_key_exists($cache_key, $this->history_cache)) return $this->history_cache[$cache_key];

        $val = '';
        // value_type: 0=float, 1=str, 2=log, 3=uint, 4=text
        $types = ($valueType === null) ? [1, 4, 0, 3, 2] : [(int) $valueType];
        foreach ($types as $h) {
            try {
                $rows = \API::History()->get([
                    'output'    => ['itemid', 'clock', 'value'],
                    'history'   => $h,
                    'itemids'   => [$itemid],
                    'sortfield' => 'clock',
                    'sortorder' => 'DESC',
                    'limit'     => 1,
                ]);
                if (is_array($rows) && isset($rows[0]['value'])) {
                    $val = trim((string) $rows[0]['value']);
                    if ($val !== '') break;
                }
            } catch (\Throwable $e) {
                // history.get may reject a wrong type — try the next one, but
                // leave a trace instead of failing silently.
                error_log('switch_visual: history.get failed itemid=' . $itemid
                    . ' history=' . $h . ': ' . $e->getMessage());
            }
        }
        // Only cache a real value: an empty result may be a transient API failure
        // or a stale value_type, so allow a later call with a different type to retry.
        if ($val !== '') $this->history_cache[$cache_key] = $val;
        return $val;
    }

    /**
     * Auto-fill summary keys the user left empty: uptime/serial resolve to the
     * exact discovered key; CPU/memory/temp resolve to wildcard patterns.
     */
    private function detectSummaryKeys(bool $auto): void {
        if (!$auto) return;

        foreach ([
            'uptime_key' => ['system.net.uptime[', 'system.hw.uptime[', 'system.uptime['],
            'serial_key' => ['system.hw.serialnumber[', 'system.serial['],
            'model_key'  => ['system.hw.model['],
        ] as $cfg => $cands) {
            if (trim((string) ($this->config[$cfg] ?? '')) !== '') continue;
            $full = $this->firstFullKey($cands);
            if ($full !== '') $this->config[$cfg] = $full;
        }

        foreach ([
            'cpu_key'         => ['system.cpu.util[', 'system.cpu['],
            'memory_key'      => ['vm.memory.util[', 'vm.memory.pused[', 'vm.memory['],
            'temperature_key' => ['sensor.temp.value[', 'sensor.temp['],
        ] as $cfg => $cands) {
            if (trim((string) ($this->config[$cfg] ?? '')) !== '') continue;
            $pre = $this->pickPrefix($cands);
            if ($pre !== '') $this->config[$cfg] = $pre . '*]';
        }
    }

    // ── Auto port build ────────────────────────────────────────────────────────

    private function fetchPortsAuto(): array {
        $hostid = trim((string) ($this->config['hostid'] ?? ''));
        $in_pat = (string) ($this->config['bw_in_pattern'] ?? '');
        if ($hostid === '' || strpos($in_pat, '*') === false) return [];

        $in_pre  = explode('*', $in_pat, 2)[0];
        $bw_bits = (bool) ($this->config['bw_bits'] ?? false);

        // Seed ports from the inbound traffic items, keyed by SNMP ifIndex.
        $by_idx = [];
        foreach ($this->all_items as $it) {
            $key = (string) $it['key_'];
            if (strpos($key, $in_pre) !== 0) continue;
            $pindex = $this->extractPortIndex($key);
            if ($pindex === null) continue;
            $by_idx[$pindex] = [
                'port_index' => $pindex,
                'real_name'  => $this->ifaceFromItem($it, $pindex),
                'bw_in'      => (float) $it['lastvalue'] / ($bw_bits ? 8.0 : 1.0),
                'bw_in_key'  => $key,
                'in_itemid'  => (string) $it['itemid'],
                'in_vtype'   => (int) $it['value_type'],
            ];
        }
        if ($by_idx === []) return [];

        // Other roles → port_index map.
        $roles = [];
        foreach ([
            'out' => 'bw_out_pattern', 'stat' => 'status_pattern', 'spd' => 'speed_pattern',
            'err_in' => 'err_in_pattern', 'err_out' => 'err_out_pattern',
            'poe' => 'poe_pattern', 'poe_pwr' => 'poe_pwr_pattern',
            'duplex' => 'duplex_pattern', 'sfp_rx' => 'sfp_rx_pwr_pattern',
            'sfp_tx' => 'sfp_tx_pwr_pattern',
        ] as $role => $cfg) {
            $roles[$role] = $this->buildIndexMap(trim((string) ($this->config[$cfg] ?? '')));
        }

        // Backfill missing real names from status/speed/out interface tags.
        foreach ($by_idx as $pindex => $rec) {
            if ($rec['real_name'] !== '') continue;
            foreach (['stat', 'spd', 'out'] as $r) {
                $it = $roles[$r][$pindex] ?? null;
                if ($it !== null) {
                    $nm = $this->tagValue($it, 'interface');
                    if ($nm !== '') { $by_idx[$pindex]['real_name'] = $nm; break; }
                }
            }
        }

        // Drop logical interfaces; initial media kind (mgmt / fiber / pending).
        $classified = [];
        foreach ($by_idx as $pindex => $rec) {
            $name = $rec['real_name'] !== '' ? $rec['real_name'] : (string) $pindex;
            if ($this->isLogicalName($name) || $this->isExcluded($name)) continue;
            $classified[$pindex] = $rec + ['real_name' => $name, 'kind' => $this->initialKind($name)];
        }

        // Split the pending (GE/Ethernet) ports into copper vs fiber.
        $this->splitPendingMedia($classified);
        if ($classified === []) return [];

        // Display order: member → copper → fiber → mgmt, then physical port number.
        $kind_order = ['copper' => 0, 'fiber' => 1, 'mgmt' => 2];
        $order = [];
        foreach ($classified as $pindex => $rec) {
            $member = self::stackMember($rec['real_name']);
            $pnum   = self::displayNum($rec['real_name'], (int) $pindex);
            $order[] = [$member, $rec['kind'], $pnum, (string) $pindex];
        }
        usort($order, static function(array $a, array $b) use ($kind_order): int {
            return ($a[0] <=> $b[0])
                ?: ($kind_order[$a[1]] <=> $kind_order[$b[1]])
                ?: ($a[2] <=> $b[2])
                ?: ($a[3] <=> $b[3]);
        });

        // Group discovered ports by member+kind, keyed by physical port number.
        // Each group is then emitted in physical-number order with any gaps
        // (admin-shutdown / notPresent ports missing from LLD) filled by gray
        // empty ports, so every physical port keeps its fixed slot on the
        // rendered panel — ports never shift or jump when others are missing.
        $by_mk = [];
        foreach ($order as [$member, $kind, $pnum, $pindex]) {
            $by_mk[$member . '|' . $kind][$pnum] = $pindex;
        }

        $ports = [];
        $gpos  = 0;
        foreach ($by_mk as $mk => $pn_map) {
            [$member, $kind] = explode('|', $mk, 2);
            $member = (int) $member;
            $nums   = array_map('intval', array_keys($pn_map));
            sort($nums);
            $min    = $nums[0];
            $max    = $nums[count($nums) - 1];
            $is_sfp = ($kind === 'fiber');

            for ($pnum = $min; $pnum <= $max; $pnum++) {
                $gpos++;
                if (!isset($pn_map[$pnum])) {
                    $ports[$gpos] = $this->emptyPort($pnum, $is_sfp);
                    // Keep the gap port in the same stack-member group as the
                    // real ports (PHP array iteration follows insertion order,
                    // so a mismatched member would split the block and push
                    // the gaps ahead of the real ports).
                    $ports[$gpos]['member'] = $member;
                    continue;
                }
                $pindex = $pn_map[$pnum];
                $rec    = $classified[$pindex];

                $it_stat   = $roles['stat'][$pindex]    ?? null;
                $it_spd    = $roles['spd'][$pindex]     ?? null;
                $it_out    = $roles['out'][$pindex]     ?? null;
                $it_errin  = $roles['err_in'][$pindex]  ?? null;
                $it_errout = $roles['err_out'][$pindex] ?? null;
                $it_poe    = $roles['poe'][$pindex]     ?? null;
                $it_poepwr = $roles['poe_pwr'][$pindex] ?? null;
                $it_duplex = $roles['duplex'][$pindex]  ?? null;
                $it_sfprx  = $roles['sfp_rx'][$pindex]  ?? null;
                $it_sfptx  = $roles['sfp_tx'][$pindex]  ?? null;

                $stat_val = $it_stat !== null ? (string) $it_stat['lastvalue'] : null;
                $status   = ($stat_val === null) ? 'up' : ($stat_val === '1' ? 'up' : 'down');
                $speed_negotiated = $it_spd !== null ? (int) $it_spd['lastvalue'] : 0;
                $bw_out   = $it_out !== null ? (float) $it_out['lastvalue'] / ($bw_bits ? 8.0 : 1.0) : 0.0;
                [$error_rate, $error_total] = $this->errorValues($it_errin, $it_errout);
                $last_seen   = $it_stat !== null ? (int) ($it_stat['lastclock'] ?? 0) : 0;
                // Filled from the active problem start (see fetchTriggers()).
                $last_change = 0;
                $poe_status  = $it_poe !== null ? (int) $it_poe['lastvalue'] : 0;
                $poe_power_mw = $it_poepwr !== null ? (int) $it_poepwr['lastvalue'] : null;
                $duplex_val  = $it_duplex !== null ? (int) $it_duplex['lastvalue'] : 0;
                $sfp_rx_pwr  = $it_sfprx !== null ? (float) $it_sfprx['lastvalue'] : null;
                $sfp_tx_pwr  = $it_sfptx !== null ? (float) $it_sfptx['lastvalue'] : null;

                // Sparkline / position maps keyed by the SNMP ifIndex.
                $this->in_itemid_map[$rec['in_itemid']] = (string) $pindex;
                $this->in_value_type[(string) $pindex]  = $rec['in_vtype'];
                if ($it_out !== null) {
                    $this->out_itemid_map[(string) $it_out['itemid']] = (string) $pindex;
                    $this->out_value_type[(string) $pindex] = (int) $it_out['value_type'];
                }
                $this->iface_to_pos[(string) $pindex] = $gpos;

                $raw = [
                    'iface_name'       => $rec['real_name'],
                    'status'           => $status,
                    'speed_negotiated' => $speed_negotiated,
                    'bw_in'            => $rec['bw_in'],
                    'bw_out'           => $bw_out,
                    'bw_in_key'        => $rec['bw_in_key'],
                    'bw_out_key'       => $it_out['key_'] ?? '',
                    'in_itemid'        => $rec['in_itemid'],
                    'out_itemid'       => ($it_out !== null) ? (string) $it_out['itemid'] : '',
                    'error_rate'       => $error_rate,
                    'error_total'      => $error_total,
                    'last_change'      => $last_change,
                    'last_seen'        => $last_seen,
                    'status_itemid'    => $it_stat !== null ? (string) $it_stat['itemid'] : '',
                    'status_vtype'     => $it_stat !== null ? (int) $it_stat['value_type'] : 3,
                    'member'           => $member,
                    'pos_in_member'    => $pnum,
                    'port_num'         => $pnum,
                    'port_kind'        => $kind,
                    'is_sfp'           => ($kind === 'fiber'),
                    'has_active_trigger' => false,
                    'trigger_desc'     => '',
                    'sparkline'        => '',
                    'poe_delivering'   => ($poe_status === 3),
                    'poe_power_mw'     => $poe_power_mw,
                    'half_duplex'      => ($duplex_val === 2),
                    'sfp_rx_pwr'       => $sfp_rx_pwr,
                    'sfp_tx_pwr'       => $sfp_tx_pwr,
                ];
                $ports[$gpos] = self::resolveState($raw, $this->config);
            }
        }

        ksort($ports);
        return $ports;
    }

    /**
     * Port identity of an item key — the SNMP ifIndex when the key carries one,
     * otherwise "n:" + interface name.
     *
     *  net.if.in[ifHCInOctets.6]                          → "6"
     *  net.if.status[ifOperStatus.4(GigabitEthernet1/0/4)]→ "4"
     *  ifInOctets["GigabitEthernet2/0/10"]                → "n:GigabitEthernet2/0/10"
     *
     * The last form MUST NOT be reduced to its trailing number: on a stack
     * (or a device with several slots) GigabitEthernet1/0/10 and
     * GigabitEthernet2/0/10 would both become 10 and overwrite each other, so
     * one member's port silently disappears from the panel.
     */
    private function extractPortIndex(string $key): ?string {
        if (!preg_match('/\[(.*)\]\s*$/', $key, $m)) return null;
        $arg  = $m[1];
        $head = trim(explode('(', $arg, 2)[0]);

        // 1) Index-style argument: "ifHCInOctets.6", "ifOperStatus.4" or "6"
        if (strpos($head, '/') === false && preg_match('/(?:^|\.)(\d+)$/', $head, $mm)) {
            return $mm[1];
        }

        // 2) Name-style argument — the name itself is the only stack-safe id
        $name = self::extractIfaceFromText($arg);
        if ($name !== '') return 'n:' . $name;

        $clean = self::cleanIface($arg);
        return ctype_digit($clean) ? $clean : null;
    }

    /** Items of a wildcard pattern keyed by their SNMP ifIndex. */
    private function buildIndexMap(string $pat): array {
        $pat = trim($pat);
        if ($pat === '' || strpos($pat, '*') === false) return [];
        $pre = explode('*', $pat, 2)[0];

        $map = [];
        foreach ($this->all_items as $it) {
            $key = (string) $it['key_'];
            if (strpos($key, $pre) !== 0) continue;
            $pindex = $this->extractPortIndex($key);
            if ($pindex !== null) $map[$pindex] = $it;
        }
        return $map;
    }

    /** Value of a named item tag (case-insensitive tag match). */
    private function tagValue(array $it, string $tag): string {
        foreach ((array) ($it['tags'] ?? []) as $t) {
            if (strcasecmp((string) $t['tag'], $tag) === 0) {
                return trim((string) $t['value']);
            }
        }
        return '';
    }

    /**
     * Best-effort interface name for an item — interface tag first, then the
     * item name / key, so panels keep working without a manually-added
     * interface tag on a fresh deployment.
     */
    private function ifaceFromItem(array $it, string $pindex): string {
        $n = $this->tagValue($it, 'interface');
        if ($n !== '') return $n;
        $n = self::extractIfaceFromText((string) ($it['name'] ?? ''));
        if ($n !== '') return $n;
        $n = self::extractIfaceFromText((string) ($it['key_'] ?? ''));
        return $n;
    }

    /** Pull a plausible physical interface name out of an item name or key. */
    private static function extractIfaceFromText(string $text): string {
        // net.if.status[ifOperStatus.10(GigabitEthernet1/0/10)] — bracketed name
        if (preg_match('/\(([^()]*[A-Za-z][^()]*)\)/', $text, $m)) {
            $inner = trim($m[1], " \t\r\n\"'");
            if (preg_match('/[A-Za-z]/', $inner)) return $inner;
        }
        // ifInOctets["GigabitEthernet1/0/10"] — quoted name
        if (preg_match('/\["([^"]+)"\]/', $text, $m)) {
            $inner = trim($m[1], " \t\r\n\"'");
            if (preg_match('/[A-Za-z]/', $inner)) return $inner;
        }
        // "接口 GigabitEthernet1/0/10: 入向流量" / "Interface br0: Bits received"
        if (preg_match('/(?:GigabitEthernet|Ten-GigabitEthernet|FastEthernet|FortyGigabitEthernet|HundredGigabitEthernet|XGigabitEthernet|M-GigabitEthernet|Ethernet|GE|XGE|Eth-Trunk|Port-Channel|Vlan-interface|Vlanif|LoopBack|InLoopBack|NULL|Register-Tunnel|br\d+|eth\d+|fei\d+|gei\d+|xe\d+)[A-Za-z0-9_.\/-]*/i', $text, $m)) {
            return $m[0];
        }
        return '';
    }

    /** Logical / virtual interface names — these never appear on the physical panel. */
    private function isLogicalName(string $n): bool {
        return (bool) preg_match(
            '/^(Vlanif|Vlan-?interface|Vlan|Bridge-Aggregation|Eth-Trunk|EthTrunk|InLoopBack|InLoopback|LoopBack|Loopback|NULL|Null|'
            . 'Console|Serial|Tunnel|Register-Tunnel|Dialer|Cellular|Nve|Cascade|Trunk|Group|Router|MP|Bundle|Vbdif|Virtual-Access|'
            . 'Virtual-Template|MFR|Voice|Bri|Async|Global|Rpr|Wlan|Ap|Lag|Pos|Br\d|^lo$|pcapif|Sit\d|M-GigabitEthernet|M-Gigabit|M-Ethernet)/i',
            $n
        );
    }

    /** First-pass media kind from the interface name (mgmt / high-speed fiber / pending). */
    private function initialKind(string $n): string {
        if (preg_match('/^(MEth|M-GigabitEthernet|M-Ethernet|Mgmt|MgmtEth|MEthernet)/i', $n)) {
            return 'mgmt';
        }
        if (preg_match(
            '/^(100GE|40GE|25GE|10GE|HGE|XGE|Ten-GigabitEthernet|XGigabitEthernet|HundredGigE|FortyGigE|'
            . 'TwentyFiveGigE|100GigEthernet|40GigEthernet|25GigEthernet|10GigEthernet|100G|40G|25G|10G|Optical|SFP\+)/i',
            $n
        )) {
            return 'fiber';
        }
        return 'pending';
    }

    /**
     * Split 'pending' ports into copper vs fiber, grouped by member/slot.
     *  - a non-zero sub-slot group with ≤8 ports is an optical uplink card → fiber;
     *  - otherwise the copper count comes from standardCopper(): a standard
     *    chassis size (8/12/16/24/28/36/44/48/52/96) taking the group's highest
     *    physical port number into account, and every port whose physical number
     *    is ≤ that size is copper.  This keeps real copper ports on a 48-port
     *    switch (e.g. GE 44–48 when some ports are admin-shutdown and thus
     *    undiscovered) from being misjudged as fiber, while ports above the
     *    standard size (e.g. GigabitEthernet 25–28 combo-SFP on a 24-port
     *    switch) stay fiber.
     */
    private function splitPendingMedia(array &$classified): void {
        $groups = [];
        foreach ($classified as $pindex => $rec) {
            if ($rec['kind'] === 'pending') {
                $groups[$this->slotKey($rec['real_name'])][] = (string) $pindex;
            }
        }

        foreach ($groups as $gkey => $pindexes) {
            usort($pindexes, function(string $a, string $b) use ($classified): int {
                $na = self::displayNum($classified[$a]['real_name'], (int) $a);
                $nb = self::displayNum($classified[$b]['real_name'], (int) $b);
                return ($na <=> $nb) ?: strcmp($a, $b);
            });

            $count = count($pindexes);
            $parts = explode('/', $gkey, 2);
            $slotY = ($parts[0] !== 'na') ? (int) ($parts[1] ?? -1) : -1;

            if ($slotY > 0 && $count <= 8) {
                foreach ($pindexes as $pindex) $classified[$pindex]['kind'] = 'fiber';
                continue;
            }

            $maxNum = 0;
            foreach ($pindexes as $pindex) {
                $maxNum = max($maxNum, self::lastNum($classified[$pindex]['real_name']));
            }
            $K = self::standardCopper($maxNum);
            foreach ($pindexes as $pindex) {
                $num = self::lastNum($classified[$pindex]['real_name']);
                $classified[$pindex]['kind'] = ($num <= $K) ? 'copper' : 'fiber';
            }
        }
    }

    /**
     * Copper port count for a group whose highest discovered port number is $maxNum.
     *
     *  - a 24-port chassis with combo SFP uplinks (25–28) has $maxNum = 26…28
     *    → copper count = 24 (the uplinks stay fiber);
     *  - a 48-port chassis where the last ports were never discovered (admin
     *    down → no LLD item) has $maxNum = 44 → copper count = 48, NOT 24.
     *
     * Rule: take the largest standard size not exceeding $maxNum; when the
     * remainder is bigger than a typical combo-uplink block (4), the group is
     * really a bigger chassis — use the next standard size up instead.
     */
    private static function standardCopper(int $maxNum): int {
        if ($maxNum <= 0) return 0;

        $std = [8, 12, 16, 24, 28, 36, 44, 48, 52, 96];

        $below = 0;              // largest standard size <= $maxNum
        $above = 0;              // smallest standard size >= $maxNum
        foreach ($std as $size) {
            if ($size <= $maxNum) $below = $size;
            if ($size >= $maxNum && $above === 0) $above = $size;
        }

        if ($below === 0)     return $maxNum;          // tiny group (2/4/6 ports)
        if ($maxNum - $below > 4) return $above ?: $maxNum;
        return $below;
    }

    /** Trailing port number of an interface name ("GigabitEthernet1/0/48" → 48). */
    private static function lastNum(string $iface): int {
        if (preg_match_all('/\d+/', $iface, $ms) && isset($ms[0]) && $ms[0] !== []) {
            return (int) end($ms[0]);
        }
        return 0;
    }

    /** Group key "member/slot" for three-level names; 'na' when unparseable. */
    private function slotKey(string $n): string {
        if (preg_match('/(\d+)[_\/](\d+)[_\/](\d+)/', $n, $m)) {
            return $m[1] . '/' . $m[2];
        }
        return 'na';
    }

    // ── Sparklines ─────────────────────────────────────────────────────────────

    /**
     * Fetch RX + TX history for all ports and return a combined SVG
     * sparkline per iface as a base64 data URL.
     *
     * @return array<string, string>  iface → 'data:image/svg+xml;base64,...'
     */
    private function fetchSparklines(): array {
        $sparkline_minutes = max(5, min(360, (int) ($this->config['sparkline_minutes'] ?? 30)));
        $time_from         = time() - ($sparkline_minutes * 60);
        $sparklines = [];   // iface → combined data URL (string)

        $in_history  = $this->batchHistory(array_keys($this->in_itemid_map),  $time_from);
        $out_history = $this->batchHistory(array_keys($this->out_itemid_map), $time_from);

        // If items deliver bits/sec, convert to bytes/sec so all display/util logic is unit-consistent
        if ($this->config['bw_bits'] ?? false) {
            foreach ($in_history  as &$s) { $s = array_map(fn($v) => $v / 8.0, $s); } unset($s);
            foreach ($out_history as &$s) { $s = array_map(fn($v) => $v / 8.0, $s); } unset($s);
        }

        // Union of all ifaces that have any history
        $ifaces = array_unique(array_merge(
            array_values($this->in_itemid_map),
            array_values($this->out_itemid_map)
        ));

        foreach ($ifaces as $iface) {
            $in_vals  = [];
            $out_vals = [];

            foreach ($this->in_itemid_map as $itemid => $mapped) {
                if ($mapped === $iface && isset($in_history[$itemid])) {
                    $in_vals = $in_history[$itemid];
                    break;
                }
            }
            foreach ($this->out_itemid_map as $itemid => $mapped) {
                if ($mapped === $iface && isset($out_history[$itemid])) {
                    $out_vals = $out_history[$itemid];
                    break;
                }
            }

            if ($in_vals === [] && $out_vals === []) continue;

            $url = self::sparklineDual($in_vals, $out_vals);
            if ($url !== '') {
                $sparklines[$iface] = $url;
            }
        }

        // Compute global aggregate sparkline — reuses the already-fetched history, no extra API calls
        $global = $this->computeGlobalSparkline($in_history, $out_history);
        return [
            'per_port'       => $sparklines,
            'global'         => $global['svg'],
            'global_peak_rx' => $global['peak_rx'],
            'global_peak_tx' => $global['peak_tx'],
        ];
    }

    /**
     * Batch-fetch history for a list of itemids, trying float (type 0) then
     * uint64 (type 3).
     *
     * @return array<string, float[]>  itemid → ordered float values
     */
    private function batchHistory(array $itemids, int $time_from): array {
        if ($itemids === []) return [];

        $result = [];
        foreach ([0, 3] as $vtype) {   // 0=float, 3=uint64
            try {
                // Newest-first: history.get caps the total row count globally
                // (limit), so DESC keeps the most RECENT points when the window
                // is long or there are many ports — ASC would return the oldest
                // 2000 and cut the trailing (latest) data off the sparklines.
                // Each series is reversed below to restore chronological order.
                $rows = \API::History()->get([
                    'output'    => ['itemid', 'clock', 'value'],
                    'itemids'   => $itemids,
                    'time_from' => $time_from,
                    'history'   => $vtype,
                    'sortfield' => 'clock',
                    'sortorder' => 'DESC',
                    'limit'     => 2000,
                ]);
                if (!is_array($rows)) continue;
                foreach ($rows as $r) {
                    $result[(string) $r['itemid']][] = (float) $r['value'];
                }
            } catch (\Throwable $e) {}
        }
        foreach ($result as &$series) {
            $series = array_reverse($series);
        }
        unset($series);
        return $result;
    }

    /**
     * Generate a side-by-side RX (green, left) + TX (blue, right) sparkline SVG
     * and return it as a base64 data URL.  Each panel has its own Y scale so
     * even a lightly-loaded TX line is readable when RX dominates.
     *
     * @param float[] $in_vals   RX sample values (30-minute window)
     * @param float[] $out_vals  TX sample values (30-minute window)
     */
    private static function sparklineDual(array $in_vals, array $out_vals): string {
        if (count($in_vals) < 2 && count($out_vals) < 2) return '';

        $total_w = 162; $h = 28; $pad = 2;
        $panel_w = 76;  $gap = 10;  // 76 + 10 + 76 = 162

        $make_panel = static function(array $vals, string $stroke, string $fill_rgba, float $ox)
                use ($panel_w, $h, $pad): string {
            $n = count($vals);
            if ($n < 2) return '';
            $max      = max($vals) ?: 1.0;
            $area_pts = [($ox + $pad) . ',' . $h];
            $line_pts = [];
            foreach ($vals as $i => $v) {
                $x          = $ox + $pad + ($i / ($n - 1)) * ($panel_w - 2 * $pad);
                $y          = $h - $pad - ($v / $max) * ($h - 2 * $pad);
                $pt         = round($x, 1) . ',' . round($y, 1);
                $area_pts[] = $pt;
                $line_pts[] = $pt;
            }
            $area_pts[] = ($ox + $panel_w - $pad) . ',' . $h;
            return '<polygon points="'  . implode(' ', $area_pts) . '" fill="' . $fill_rgba . '"/>'
                 . '<polyline points="' . implode(' ', $line_pts)
                 . '" fill="none" stroke="' . $stroke . '" stroke-width="1.5" stroke-linejoin="round"/>';
        };

        $tx_ox   = $panel_w + $gap;
        // Convert bytes/sec to bits/sec for display (network engineers expect Mbps/Gbps)
        $lbl_in  = count($in_vals)  >= 2 ? self::fmtBwShort(max($in_vals)  * 8) . 'bps' : '';
        $lbl_out = count($out_vals) >= 2 ? self::fmtBwShort(max($out_vals) * 8) . 'bps' : '';

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $total_w . '" height="' . $h . '">'
             // panel backgrounds
             . '<rect x="0" y="0" width="' . $panel_w . '" height="' . $h . '" fill="#0a0e14" rx="2"/>'
             . '<rect x="' . $tx_ox . '" y="0" width="' . $panel_w . '" height="' . $h . '" fill="#0a0e14" rx="2"/>'
             // chart data
             . $make_panel($in_vals,  '#27c060', 'rgba(39,192,96,0.25)',  0)
             . $make_panel($out_vals, '#4499ff', 'rgba(68,153,255,0.2)',  $tx_ox)
             // channel labels (left side)
            . '<text x="3" y="9" font-size="7" font-family="monospace" fill="#27c060" font-weight="bold">接收</text>'
            . '<text x="' . ($tx_ox + 3) . '" y="9" font-size="7" font-family="monospace" fill="#4499ff" font-weight="bold">发送</text>'
             // peak-value scale (right side)
             . ($lbl_in  !== '' ? '<text x="' . ($panel_w - 2) . '" y="10" font-size="7" font-family="monospace" fill="#38b870" font-weight="bold" text-anchor="end">' . htmlspecialchars($lbl_in)  . '</text>' : '')
             . ($lbl_out !== '' ? '<text x="' . ($tx_ox + $panel_w - 2) . '" y="10" font-size="7" font-family="monospace" fill="#5599ff" font-weight="bold" text-anchor="end">' . htmlspecialchars($lbl_out) . '</text>' : '')
             . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Sum per-port history (already fetched) into 40 time-normalised bins
     * to produce a global aggregate sparkline for the whole switch.
     * No extra API calls — reuses $in_history / $out_history from fetchSparklines().
     *
     * @param array<string, float[]> $in_history   itemid → ordered float values
     * @param array<string, float[]> $out_history  itemid → ordered float values
     */
    private function computeGlobalSparkline(array $in_history, array $out_history): array {
        $n = 40;
        $in_totals  = array_fill(0, $n, 0.0);
        $out_totals = array_fill(0, $n, 0.0);

        foreach ($in_history as $series) {
            if (count($series) < 2) continue;
            foreach (self::resample($series, $n) as $i => $v) {
                $in_totals[$i] += $v;
            }
        }
        foreach ($out_history as $series) {
            if (count($series) < 2) continue;
            foreach (self::resample($series, $n) as $i => $v) {
                $out_totals[$i] += $v;
            }
        }

        if (max($in_totals) <= 0.0 && max($out_totals) <= 0.0) {
            return ['svg' => '', 'peak_rx' => 0.0, 'peak_tx' => 0.0];
        }
        return self::sparklineGlobal($in_totals, $out_totals);
    }

    /**
     * Linear-interpolation resample of $vals to exactly $n evenly-spaced points.
     *
     * @param  float[] $vals  source series (≥ 1 element)
     * @return float[]        resampled series of length $n
     */
    private static function resample(array $vals, int $n): array {
        $count = count($vals);
        if ($count === 0) return array_fill(0, $n, 0.0);
        if ($count === 1) return array_fill(0, $n, $vals[0]);
        $result = [];
        for ($i = 0; $i < $n; $i++) {
            $pos      = ($i / ($n - 1)) * ($count - 1);
            $lo       = (int) $pos;
            $hi       = min($lo + 1, $count - 1);
            $frac     = $pos - $lo;
            $result[] = $vals[$lo] * (1.0 - $frac) + $vals[$hi] * $frac;
        }
        return $result;
    }

    /**
     * Generate a full-width global aggregate sparkline (RX green + TX blue overlaid)
     * as a viewBox SVG data URL.  No fixed pixel width — CSS sets the display size.
     *
     * @param float[] $in_vals   aggregated RX values (40 points)
     * @param float[] $out_vals  aggregated TX values (40 points)
     */
    private static function sparklineGlobal(array $in_vals, array $out_vals): array {
        $n   = count($in_vals);
        $w   = 320; $h = 22; $pad = 2;
        $max = max(max($in_vals ?: [0.0]), max($out_vals ?: [0.0])) ?: 1.0;

        $make_area = static function(array $vals, string $stroke, string $fill)
                use ($n, $w, $h, $pad, $max): string {
            if ($n < 2 || max($vals) <= 0.0) return '';
            $area = [$pad . ',' . $h];
            $line = [];
            foreach ($vals as $i => $v) {
                $x      = $pad + ($i / ($n - 1)) * ($w - 2 * $pad);
                $y      = $h - $pad - ($v / $max) * ($h - 2 * $pad);
                $pt     = round($x, 1) . ',' . round($y, 1);
                $area[] = $pt;
                $line[] = $pt;
            }
            $area[] = ($w - $pad) . ',' . $h;
            return '<polygon points="' . implode(' ', $area) . '" fill="' . $fill . '"/>'
                 . '<polyline points="' . implode(' ', $line)
                 . '" fill="none" stroke="' . $stroke . '" stroke-width="1.5" stroke-linejoin="round"/>';
        };

        // No text in the SVG — text stretches with background-image on wide chassis.
        // Peak labels are rendered as HTML elements in the view instead.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none">'
             . '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#0a0e14" rx="3"/>'
             . $make_area($in_vals,  '#27c060', 'rgba(39,192,96,0.22)')
             . $make_area($out_vals, '#4499ff', 'rgba(68,153,255,0.18)')
             . '</svg>';

        return [
            'svg'     => 'data:image/svg+xml;base64,' . base64_encode($svg),
            'peak_rx' => count($in_vals)  ? max($in_vals)  : 0.0,
            'peak_tx' => count($out_vals) ? max($out_vals) : 0.0,
        ];
    }

    /**
     * Format a raw history value as a compact scale label for SVG.
     * No unit is assumed — values may be bytes/sec, octets, or deltas depending
     * on item configuration.  Just conveys the order of magnitude.
     */
    private static function fmtBwShort(float $val): string {
        $v = abs($val);
        if ($v >= 1e12) return round($v / 1e12, 1) . 'T';
        if ($v >= 1e9)  return round($v / 1e9,  1) . 'G';
        if ($v >= 1e6)  return round($v / 1e6,  1) . 'M';
        if ($v >= 1e3)  return round($v / 1e3,  0) . 'K';
        return max(1, (int) $v) . '';
    }

    // ── Down duration ──────────────────────────────────────────────────────────

    /**
     * Approximate "down since" for ports that are down.
     *
     * Zabbix keeps no state-change table for items and items.lastclock is only
     * the last *poll* time — using it produced the constant, wrong "1 min".
     * The real flip is found in the item history: a geometric ladder of probes
     * ("was ifOperStatus still 1 x seconds ago?") narrows the moment the port
     * went down.  One batched history.get per ladder step serves every port of
     * the host, so the cost does not grow with the port count.
     *
     * Exact problem start (fetchTriggers) overrides this afterwards.
     */
    private function fillDownSince(array &$ports): void {
        $targets = [];   // port position → status itemid
        $vtypes  = [];   // status itemid → value_type
        foreach ($ports as $pos => $p) {
            if (($p['status'] ?? '') !== 'down') continue;
            $iid = (string) ($p['status_itemid'] ?? '');
            if ($iid === '') continue;
            $targets[$pos] = $iid;
            $vtypes[$iid]  = (int) ($p['status_vtype'] ?? 3);
        }
        if ($targets === []) return;

        $now    = time();
        // 5 min … 30 days (Zabbix default history retention), ~2× steps
        $ladder = [300, 600, 1200, 2400, 4800, 9600, 19200, 38400, 76800,
                   153600, 307200, 614400, 1228800, 2592000];
        $prev   = [];   // pos → last age at which the port was still DOWN
        $up_at  = [];   // pos → first age at which the port was still UP
        $seen   = [];   // pos → at least one history value was actually found

        foreach ($ladder as $age) {
            $items = [];
            foreach ($targets as $pos => $iid) {
                if (isset($up_at[$pos])) continue;
                $items[$iid] = $vtypes[$iid];
            }
            if ($items === []) break;

            $vals = $this->statusSnapshot($items, $now - $age);
            foreach ($targets as $pos => $iid) {
                if (isset($up_at[$pos]) || !array_key_exists($iid, $vals)) continue;
                $seen[$pos] = true;
                if ((string) $vals[$iid] === '1') {
                    $up_at[$pos] = $age;
                } else {
                    $prev[$pos] = $age;
                }
            }
        }

        $window = end($ladder);
        foreach ($targets as $pos => $iid) {
            if (!isset($up_at[$pos])) {
                // No history data at all is NOT the same as "down for 30 days".
                // Only claim the window as a floor when we actually saw data.
                if (empty($seen[$pos])) continue;
                $ports[$pos]['last_change']      = $now - $window;
                $ports[$pos]['down_since_floor'] = true;
                continue;
            }
            $hi = $up_at[$pos];              // still up at now-hi → down for < hi
            $lo = $prev[$pos] ?? 0;          // down at now-lo      → down for > lo
            $ports[$pos]['last_change'] = $now - (int) (($hi + $lo) / 2);
        }
    }

    /**
     * Newest stored value of every item at or before $ts (one API call).
     *
     * @param array<string,int> $items  itemid → value_type
     * @return array<string,string>     itemid → value
     */
    private function statusSnapshot(array $items, int $ts): array {
        $by_type = [];
        foreach ($items as $iid => $vt) {
            $by_type[(int) $vt][] = (string) $iid;
        }

        $out = [];
        foreach ($by_type as $vt => $itemids) {
            try {
                $rows = \API::History()->get([
                    'output'    => ['itemid', 'value'],
                    'history'   => (int) $vt,
                    'itemids'   => $itemids,
                    'time_till' => $ts,
                    'sortfield' => 'clock',
                    'sortorder' => 'DESC',
                    // A dense item must not starve the others in one shared call.
                    'limit'     => count($itemids) * 20,
                ]);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ((array) $rows as $row) {
                $iid = (string) ($row['itemid'] ?? '');
                // DESC order → the first row per item is the newest one ≤ $ts
                if ($iid !== '' && !isset($out[$iid])) $out[$iid] = (string) ($row['value'] ?? '');
            }
        }
        return $out;
    }

    // ── Triggers ───────────────────────────────────────────────────────────────
    /**
     * Fetch active triggers for the host and return a map of iface → trigger info
     * for ports that are currently in a problem state.  Only triggers whose items
     * match a configured port key pattern are returned.
     *
     * "clock" is the start of the current problem (problem.get, i.e. the moment
     * the trigger fired) — this is what the tooltip shows as "Down for".  It is
     * NOT the item's lastclock (last data collection), which is always ~now.
     *
     * @return array<string, array{desc: string, priority: int, clock: int}>
     */
    private function fetchTriggers(): array {
        $hostid = (string) ($this->config['hostid'] ?? '');
        if ($hostid === '' || $this->iface_to_pos === []) return [];

        $patterns = array_values(array_filter([
            $this->config['bw_in_pattern']  ?? '',
            $this->config['bw_out_pattern'] ?? '',
            $this->config['status_pattern'] ?? '',
            $this->config['speed_pattern']  ?? '',
        ], static fn(string $p): bool => strpos($p, '*') !== false));

        if ($patterns === []) return [];

        // Problem start per triggerid (only unresolved problems are returned).
        $started = [];
        try {
            $rows = \API::Problem()->get([
                'output'  => ['eventid', 'objectid', 'clock'],
                'hostids' => [$hostid],
            ]);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $tid = (string) ($row['objectid'] ?? '');
                    if ($tid !== '') $started[$tid] = (int) ($row['clock'] ?? 0);
                }
            }
        } catch (\Throwable $e) {}

        $problems = [];   // iface → ['desc' => string, 'priority' => int, 'clock' => int]
        try {
            $triggers = \API::Trigger()->get([
                'output'        => ['triggerid', 'description', 'priority', 'value'],
                'hostids'       => [$hostid],
                'filter'        => ['value' => 1],   // TRIGGER_VALUE_TRUE = problem
                'monitored'     => true,
                'skipDependent' => true,
                'active'        => true,
                'selectItems'   => ['key_'],
            ]);
            if (!is_array($triggers)) return [];

            foreach ($triggers as $trig) {
                $priority = (int)    ($trig['priority']    ?? 0);
                $desc     = (string) ($trig['description'] ?? '');
                $clock    = (int)    ($started[(string) ($trig['triggerid'] ?? '')] ?? 0);
                $matched  = false;
                foreach ((array) ($trig['items'] ?? []) as $item) {
                    if ($matched) break;
                    $key = (string) ($item['key_'] ?? '');
                    foreach ($patterns as $pat) {
                        $iface = $this->ifaceKeyForTrigger($pat, $key);
                        if ($iface !== null) {
                            // Keep highest-priority trigger per iface
                            if (!isset($problems[$iface]) || $priority > $problems[$iface]['priority']) {
                                $problems[$iface] = ['desc' => $desc, 'priority' => $priority, 'clock' => $clock];
                            }
                            $matched = true;
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {}

        return $problems;
    }

    // ── Aliases ────────────────────────────────────────────────────────────────

    private function fetchAliases(): array {
        $hostid    = (string) ($this->config['hostid']       ?? '');
        $alias_pat = trim((string) ($this->config['alias_pattern'] ?? ''));

        if ($hostid === '' || $alias_pat === '' || strpos($alias_pat, '*') === false) return [];

        $aliases = [];
        try {
            $items = \API::Item()->get([
                'output'                 => ['itemid', 'key_', 'lastvalue', 'value_type'],
                'hostids'                => [$hostid],
                'search'                 => ['key_' => $alias_pat],
                'searchWildcardsEnabled' => true,
                'webitems'               => true,
            ]);
            if (is_array($items)) {
                foreach ($items as $item) {
                    // Use the same identity as the port map: ifIndex for net.if.*
                    // keys, "n:<name>" for name-style keys. Raw wildcard fragment
                    // would never match a name-style iface_to_pos entry.
                    $iface = $this->ifaceKeyForTrigger($alias_pat, (string) $item['key_']);
                    if ($iface === null) continue;
                    $val = trim((string) ($item['lastvalue'] ?? ''));
                    if ($val === '') {
                        $val = $this->historyFallback($item['itemid'] ?? '', $item['value_type'] ?? null);
                    }
                    $aliases[$iface] = $val;
                }
            }
        } catch (\Throwable $e) {}

        if ($aliases === []) return [];

        // Reuse the position map built by fetchPorts() — it already applied
        // exclusions, port-index offsets and stack-member ordering, so alias
        // positions always match the rendered ports.
        $indexed = [];
        foreach ($aliases as $iface => $val) {
            $pos = $this->iface_to_pos[(string) $iface] ?? null;
            if ($pos !== null) {
                $indexed[$pos] = $val;
            }
        }
        return $indexed;
    }

    // ── Summary ────────────────────────────────────────────────────────────────

    private function fetchSummary(): array {
        $hostid = (string) ($this->config['hostid'] ?? '');
        $result = ['ip' => '', 'hostname' => '', 'vendor' => '', 'uptime' => '', 'serial' => '', 'model' => '', 'cpu' => '', 'memory' => '', 'temperature' => '', 'temperatures' => [], 'temperature_alarm' => false, 'poe_total' => '', 'poe_max' => '', 'fan_status' => '', 'fan_failed' => 0];

        if ($hostid === '') return $result;

        try {
            $hosts = \API::Host()->get([
                'output'           => ['hostid', 'name'],
                'hostids'          => [$hostid],
                'selectInterfaces' => ['ip', 'dns', 'type', 'main', 'useip'],
            ]);
            if (is_array($hosts) && !empty($hosts[0])) {
                $result['hostname'] = (string) ($hosts[0]['name'] ?? '');
                if (!empty($hosts[0]['interfaces'])) {
                    foreach ($hosts[0]['interfaces'] as $iface) {
                        if ((int) $iface['main'] === 1) {
                            $result['ip'] = ((int) $iface['useip'] === 1) ? $iface['ip'] : $iface['dns'];
                            break;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {}

        // Exact single-key items (uptime, serial, model, PoE)
        $key_map = [];
        foreach (['uptime_key' => 'uptime', 'serial_key' => 'serial', 'model_key' => 'model',
                  'poe_total_key' => 'poe_total', 'poe_max_key' => 'poe_max'] as $cfg => $field) {
            $k = trim((string) ($this->config[$cfg] ?? ''));
            if ($k !== '') $key_map[$k] = $field;
        }

        if ($key_map !== []) {
            try {
                $items = \API::Item()->get([
                    'output'   => ['itemid', 'key_', 'lastvalue', 'value_type'],
                    'hostids'  => [$hostid],
                    'filter'   => ['key_' => array_keys($key_map)],
                    'webitems' => true,
                ]);
                if (is_array($items)) {
                    foreach ($items as $item) {
                        $field = $key_map[(string) $item['key_']] ?? null;
                        if ($field === null) continue;
                        $val = (string) ($item['lastvalue'] ?? '');
                        if ($val === '') {
                            $val = $this->historyFallback($item['itemid'] ?? '', $item['value_type'] ?? null);
                        }
                        $result[$field] = ($field === 'uptime') ? self::formatUptime((float) $val) : $val;
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Sangfor AC reports a multi-line key=value blob at the model OID; normalize.
        if (preg_match('/model=(\S+)/', (string) ($result['model'] ?? ''), $m)) {
            $result['model'] = $m[1];
        }
        // Pattern-based metrics (CPU / memory / temperature) — wildcard or exact key
        $temp_thr = max(0.0, (float) ($this->config['temperature_threshold'] ?? 0));

        $cpu = $this->summaryPatternValues(trim((string) ($this->config['cpu_key'] ?? '')));
        if ($cpu !== []) $result['cpu'] = (string) round(max($cpu), 1);

        $mem = $this->summaryPatternValues(trim((string) ($this->config['memory_key'] ?? '')));
        if ($mem !== []) $result['memory'] = (string) round(max($mem), 1);

        // Multiple temperature sensors: panel shows the max, hover shows all;
        // alarm flag when the hottest sensor reaches the configured threshold
        $temps = $this->summaryPatternValues(trim((string) ($this->config['temperature_key'] ?? '')));
        if ($temps !== []) {
            $result['temperature']  = (string) round(max($temps), 1);
            $result['temperatures'] = $temps;
            if ($temp_thr > 0.0 && max($temps) >= $temp_thr) {
                $result['temperature_alarm'] = true;
            }
        }

        $fan_pat = trim((string) ($this->config['fan_pattern']  ?? ''));
        $fan_ok  = (int)         ($this->config['fan_ok_value'] ?? 3);
        if ($fan_pat !== '' && $hostid !== '') {
            try {
                $fan_items = \API::Item()->get([
                    'output'                 => ['key_', 'lastvalue'],
                    'hostids'                => [$hostid],
                    'search'                 => ['key_' => $fan_pat],
                    'searchWildcardsEnabled' => true,
                    'webitems'               => true,
                ]);
                if (is_array($fan_items) && $fan_items !== []) {
                    $fan_total = count($fan_items);
                    $fan_good  = 0;
                    foreach ($fan_items as $fi) {
                        if ((int) $fi['lastvalue'] === $fan_ok) $fan_good++;
                    }
                    $result['fan_status'] = $fan_good . '/' . $fan_total;
                    $result['fan_failed'] = $fan_total - $fan_good;
                }
            } catch (\Throwable $e) {}
        }

        // Fall back to auto-detected identity when no explicit item supplied it.
        if ($result['vendor'] === '') $result['vendor'] = (string) ($this->detected['vendor'] ?? '');
        if ($result['model']  === '') $result['model']  = (string) ($this->detected['model']  ?? '');

        return $result;
    }

    // ── State resolution ───────────────────────────────────────────────────────

    /**
     * Split the error items of one port into
     *  [0] errors/second — only items that are already rate-preprocessed
     *      (ZBX_PREPROC_DELTA_SPEED) can be compared with a rate threshold;
     *  [1] cumulative error total — raw counters (ifInErrors without any
     *      preprocessing), shown for information but never used for the state.
     *
     * @param array|null $in_item  ['lastvalue' => …, 'itemid' => …] or null
     * @param array|null $out_item same
     * @return array{0: float, 1: int}
     */
    private function errorValues(?array $in_item, ?array $out_item): array {
        $rate = 0.0;
        $total = 0;
        foreach ([$in_item, $out_item] as $it) {
            if ($it === null) continue;
            $val = (float) ($it['lastvalue'] ?? $it['value'] ?? 0);
            if ($val <= 0) continue;
            if (isset($this->rate_items[(string) ($it['itemid'] ?? '')])) {
                $rate += $val;
            } else {
                $total += (int) $val;
            }
        }
        return [$rate, $total];
    }

    public static function resolveState(array $raw, array $config = []): array {
        $speed_raw    = (int)   ($raw['speed_negotiated'] ?? 0);
        // ifHighSpeed returns Mbps (e.g. 1000 for 1 Gbps); ifSpeed returns bps (e.g. 1_000_000_000).
        // Normalize to bytes/sec so we can compare directly with bw_in/bw_out (bytes/sec).
        $speed_mbps   = $speed_raw >= 1_000_000 ? (int) round($speed_raw / 1_000_000) : $speed_raw;
        $speed_Bps    = $speed_mbps * 125_000;  // 1 Mbps = 125,000 B/s
        $bw_in        = (float) ($raw['bw_in']  ?? 0.0);
        $bw_out       = (float) ($raw['bw_out'] ?? 0.0);
        $util_pct     = ($speed_Bps > 0) ? round(($bw_in  / $speed_Bps) * 100, 2) : 0.0;
        $util_pct_out = ($speed_Bps > 0) ? round(($bw_out / $speed_Bps) * 100, 2) : 0.0;

        if ($raw['status'] === 'down') {
            return array_merge($raw, ['state' => 'gray', 'util_pct' => 0.0, 'util_pct_out' => 0.0, 'warnings' => []]);
        }

        $state    = 'green';
        $warnings = [];
        // errors/second (rate items only — see errorValues())
        $err      = (float) ($raw['error_rate'] ?? 0.0);
        $crit     = (float) ($config['crit_err_threshold']  ?? 10.0);
        $warn     = (float) ($config['warn_err_threshold']  ?? 1.0);
        $util_thr = (float) ($config['warn_util_threshold'] ?? 80.0);

        // Active triggers are applied later in fetchAll(); at this point every
        // port has has_active_trigger=false, so do not branch on it here.
        if ($err > 0 && $crit > 0 && $err >= $crit) {
            $state = 'red';
        } elseif ($err > 0 && $warn > 0 && $err >= $warn) {
            $state = 'amber';
            $warnings[] = sprintf(Translation::t('Errors %.2f/s'), $err);
        } elseif ($util_thr > 0 && ($util_pct >= $util_thr || $util_pct_out >= $util_thr)) {
            $state = 'amber';
            $warnings[] = sprintf(Translation::t('Utilization > %.0f%%'), $util_thr);
        }

        return array_merge($raw, ['state' => $state, 'util_pct' => $util_pct, 'util_pct_out' => $util_pct_out, 'warnings' => $warnings]);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Whether an interface should be excluded from auto-detected ports.
     * Entries are comma/space separated (ASCII or full-width separators):
     * pure digits match the extracted iface exactly, globs (*) match the
     * full name, anything else matches as a case-insensitive SUBSTRING —
     * so "vlan" excludes "Vlan-interface40 Interface" even when the item
     * key wraps the name in quotes.
     */
    private function isExcluded(string $iface): bool {
        $raw = trim((string) ($this->config['exclude_ports'] ?? ''));
        if ($raw === '') return false;

        $parts = preg_split('/[\s,;，、；]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) return false;

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') continue;
            if (strpos($part, '*') !== false) {
                $re = '/^' . str_replace('\*', '.*', preg_quote($part, '/')) . '$/i';
                if (preg_match($re, $iface)) return true;
            } elseif (ctype_digit($part)) {
                if ($iface === $part) return true;
            } elseif (stripos($iface, $part) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Strip surrounding whitespace and quotes from an interface name extracted
     * from an item key.  Discovered keys are usually quoted (e.g.
     * ifInOctets["Vlan-interface40 Interface"]) — without this the exclude
     * prefix "vlan" would never match because of the leading quote.
     */
    private static function cleanIface(string $iface): string {
        return trim($iface, " \t\r\n\"'");
    }

    /**
     * Stack member number parsed from the interface name (aiops rule):
     * "GigabitEthernet2/0/3" → member 2, port 3.  Names without a three-level
     * X/Y/Z (or X_Y_Z) numeric suffix carry no member info → 0 (standalone).
     */
    private static function stackMember(string $iface): int {
        if (preg_match('/(\d+)[_\/](\d+)[_\/](\d+)/', $iface, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Physical port label for display: the trailing number of the interface
     * name ("GigabitEthernet1/0/5" shows as port 5, "Ethernet3" as 3), so
     * stacked members and excluded ports keep their real panel numbering.
     * Falls back to the member-local sequence number when the name carries
     * no digits, and to the sequence for numeric ifIndex-style keys.
     */
    private static function displayNum(string $iface, int $fallback): int {
        if (ctype_digit($iface)) return $fallback;
        if (preg_match('/(\d+)[_\/](\d+)[_\/](\d+)/', $iface, $m)) return (int) $m[3];
        if (preg_match_all('/(\d+)/', $iface, $ms) && isset($ms[1]) && $ms[1] !== []) {
            return (int) end($ms[1]);
        }
        return $fallback;
    }

    /**
     * Map a trigger's item key to the same port identity the port map uses.
     * Auto-detect: the SNMP ifIndex (extractPortIndex), because net.if.status
     * keys wrap the index ("net.if.status[ifOperStatus.4]") while the port map
     * is keyed by "4" — the raw wildcard fragment would never match.
     * Manual mode: the wildcard fragment, which is the configured identifier.
     */
    private function ifaceKeyForTrigger(string $pattern, string $key): ?string {
        $fragment = self::matchWildcard($pattern, $key);
        if ($fragment === null) return null;
        if (!empty($this->config['auto_detect_ports'])) {
            $id = $this->extractPortIndex($key);
            if ($id !== null) return $id;
        }
        return $fragment;
    }

    private static function matchWildcard(string $pattern, string $key): ?string {
        $parts  = explode('*', $pattern, 2);
        $before = preg_quote($parts[0], '/');
        $after  = isset($parts[1]) ? preg_quote($parts[1], '/') : '';
        if (!preg_match('/^' . $before . '(.+)' . $after . '$/', $key, $m)) return null;
        return $m[1];
    }

    /**
     * Fuzzy-fetch items matching a wildcard pattern (e.g. net.if.status[*],
     * net.if.speed[*]) and return them keyed by a known port iface.  When the
     * wildcard fragment is not exactly one of the port ifaces (typical for
     * net.if.* keys such as net.if.status[ifOperStatus.4(GigabitEthernet1/0/4)]),
     * the embedded interface identifier is resolved with bestIfaceMatch().
     *
     * @return array<string, array{key: string, value: string, lastclock: int, itemid: string, value_type: int}>
     */
    private function fetchPatternMap(string $pattern, array $ifaces): array {
        if ($pattern === '' || strpos($pattern, '*') === false) return [];

        try {
            $rows = \API::Item()->get([
                'output'                 => ['key_', 'lastvalue', 'lastclock', 'itemid', 'value_type'],
                'hostids'                => [(string) ($this->config['hostid'] ?? '')],
                'search'                 => ['key_' => $pattern],
                'searchWildcardsEnabled' => true,
                'webitems'               => true,
            ]);
        } catch (\Throwable $e) {
            return [];
        }

        if (!is_array($rows)) return [];

        // clean iface name → raw iface (raw keys keep quotes; matching uses cleaned names)
        $known = [];
        foreach ($ifaces as $if) {
            $known[self::cleanIface((string) $if)] = (string) $if;
        }

        $map = [];
        foreach ($rows as $r) {
            $wild = self::matchWildcard($pattern, (string) $r['key_']);
            if ($wild === null) continue;
            $clean = self::cleanIface($wild);
            $raw_iface = $known[$clean] ?? $known[$wild] ?? null;
            if ($raw_iface === null) {
                $best = self::bestIfaceMatch($clean, array_keys($known));
                if ($best === null) continue;
                $raw_iface = $known[$best];
            }
            $map[$raw_iface] = [
                'key'        => (string) $r['key_'],
                'value'      => (string) $r['lastvalue'],
                'lastclock' => (int)    ($r['lastclock'] ?? 0),
                'itemid'     => (string) $r['itemid'],
                'value_type' => (int)    $r['value_type'],
            ];
        }
        return $map;
    }

    /**
     * Pick the known iface that best matches a wildcard-matched item-key
     * fragment.  Preference is given to the match that ends closest to the
     * end of the fragment (the trailing SNMP index, e.g. the "4" in
     * ifOperStatus.4(GigabitEthernet1/0/4)) — the usual per-port id.
     *
     * @param string[] $clean_names  cleaned iface names
     */
    private static function bestIfaceMatch(string $haystack, array $clean_names): ?string {
        $best       = null;
        $best_score = -1;
        foreach ($clean_names as $name) {
            $name = (string) $name;
            if ($name === '') continue;
            $pos = strrpos($haystack, $name);
            if ($pos === false) continue;
            $score = ($pos + strlen($name)) * 1000 - strlen($name);
            if ($score > $best_score) {
                $best       = $name;
                $best_score = $score;
            }
        }
        return $best;
    }

    /**
     * Return numeric last-values for a summary metric pattern (CPU / memory /
     * temperature).  Wildcard patterns use item search; exact keys use filter.
     *
     * @return float[]
     */
    private function summaryPatternValues(string $pattern): array {
        if ($pattern === '') return [];

        try {
            if (strpos($pattern, '*') !== false) {
                $items = \API::Item()->get([
                    'output'                 => ['key_', 'lastvalue'],
                    'hostids'                => [(string) ($this->config['hostid'] ?? '')],
                    'search'                 => ['key_' => $pattern],
                    'searchWildcardsEnabled' => true,
                    'webitems'               => true,
                ]);
            } else {
                $items = \API::Item()->get([
                    'output'   => ['key_', 'lastvalue'],
                    'hostids'  => [(string) ($this->config['hostid'] ?? '')],
                    'filter'   => ['key_' => [$pattern]],
                    'webitems' => true,
                ]);
            }
        } catch (\Throwable $e) {
            return [];
        }

        if (!is_array($items)) return [];

        $values = [];
        foreach ($items as $item) {
            $values[] = (float) $item['lastvalue'];
        }
        return $values;
    }

    private function emptyPort(int $pos, bool $is_sfp): array {
        return [
            'iface_name'         => (string) $pos,
            'status'             => 'down',
            'speed_negotiated'   => 0,
            'bw_in'              => 0.0,
            'bw_out'             => 0.0,
            'bw_in_key'          => '',
            'bw_out_key'         => '',
            'error_rate'         => 0.0,
            'error_total'        => 0,
            'util_pct'           => 0.0,
            'util_pct_out'       => 0.0,
            'state'              => 'gray',
            'warnings'           => [],
            'last_change'        => 0,
            'status_itemid'      => '',
            'status_vtype'       => 3,
            'member'             => 0,
            'pos_in_member'      => $pos,
            'port_num'           => $pos,
            'port_kind'          => $is_sfp ? 'fiber' : 'copper',
            'is_sfp'             => $is_sfp,
            'has_active_trigger' => false,
            'trigger_desc'       => '',
            'sparkline'          => '',
            'poe_delivering'     => false,
            'poe_power_mw'       => null,
            'half_duplex'        => false,
            'sfp_rx_pwr'         => null,
            'sfp_tx_pwr'         => null,
        ];
    }

    private static function formatUptime(float $s): string {
        if ($s <= 0.0) return '';
        $t = (int) $s;   // modulo needs an int; make the truncation explicit
        $d = (int) ($t / 86400);
        $h = (int) (($t % 86400) / 3600);
        $m = (int) (($t % 3600) / 60);
        if ($d > 0) return $d . Translation::t('d') . ' ' . $h . Translation::t('h');
        if ($h > 0) return $h . Translation::t('h') . ' ' . $m . Translation::t('m');
        return $m . Translation::t('m');
    }
}
