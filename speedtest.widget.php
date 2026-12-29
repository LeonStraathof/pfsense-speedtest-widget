<?php

/*
 * speedtest.widget.php
 *
 * Copyright (c) 2020 Alon Noy
 * Copyright (c) 2024 Leon Straathof (modified for official Ookla speedtest CLI)
 * Copyright (c) 2026 Community Contributors (Ookla 1.3.0+, IPv4/IPv6 selector & capability tags, CLI cron mode, Telemetry)
 *
 * Licensed under the GPL, Version 3.0
 */

if (php_sapi_name() === 'cli') {
	require_once("config.inc");
	require_once("util.inc");
	require_once("interfaces.inc");
	if (isset($argv[1])) {
		$_REQUEST['serverid'] = $argv[1];
		$_REQUEST['ipver'] = isset($argv[2]) ? $argv[2] : 'auto';
		$_REQUEST['exclude_id'] = isset($argv[3]) ? $argv[3] : '';
	}
} else {
	require_once("guiconfig.inc");
	require_once("interfaces.inc");
}

function get_wan_bind_flag($ipver) {
	if ($ipver === 'ipv4') {
		$ip = get_interface_ip("wan");
		return (!empty($ip) && is_ipaddrv4($ip)) ? " --ip=" . escapeshellarg($ip) : "";
	}
	// For 'auto' and 'ipv6', let FreeBSD choose the source address automatically
	return "";
}


function get_host_ip_support($host) {
	if (empty($host)) {
		return array('v4' => true, 'v6' => false, 'tag' => 'v4');
	}
	$has_v4 = !empty(@dns_get_record($host, DNS_A));
	$has_v6 = !empty(@dns_get_record($host, DNS_AAAA));
	if ($has_v4 && $has_v6) {
		$tag = 'v4/v6';
	} elseif ($has_v6) {
		$tag = 'v6';
	} else {
		$tag = 'v4';
	}
	return array('v4' => $has_v4, 'v6' => $has_v6, 'tag' => $tag);
}

function export_speedtest_telemetry($json_str) {
	$data = json_decode($json_str, true);
	if (!is_array($data) || !isset($data['ping'], $data['download'], $data['upload'])) {
		return;
	}

	$ext_ip = isset($data['interface']['externalIp']) ? $data['interface']['externalIp'] : '';
	$proto = (strpos($ext_ip, ':') !== false) ? 'ipv6' : 'ipv4';
	$srv_id = isset($data['server']['id']) ? (int)$data['server']['id'] : 0;
	$srv_name = isset($data['server']['name']) ? preg_replace('/[^a-zA-Z0-9 _.-]/', '', $data['server']['name']) : 'unknown';

	$dl_bps = round($data['download']['bandwidth'] * 8, 0);
	$ul_bps = round($data['upload']['bandwidth'] * 8, 0);
	$dl_mbit = round(($data['download']['bandwidth'] * 8) / 1000000, 2);
	$ul_mbit = round(($data['upload']['bandwidth'] * 8) / 1000000, 2);
	$ping_ms = round($data['ping']['latency'], 2);
	$jitter_ms = isset($data['ping']['jitter']) ? round($data['ping']['jitter'], 2) : 0;
	$loss = isset($data['packetLoss']) ? round((float)$data['packetLoss'], 2) : 0;
	$res_url = isset($data['result']['url']) ? $data['result']['url'] : 'n/a';
	$ts = time();

	$prom_dir = "/var/tmp/node_exporter";
	if (!is_dir($prom_dir)) {
		@mkdir($prom_dir, 0755, true);
	}

	$labels = 'protocol="' . $proto . '",server_id="' . $srv_id . '",server_name="' . $srv_name . '"';
	$prom  = "# HELP pfsense_speedtest_download_bits_per_second Download speed in bits per second\n";
	$prom .= "# TYPE pfsense_speedtest_download_bits_per_second gauge\n";
	$prom .= "pfsense_speedtest_download_bits_per_second{" . $labels . "} " . $dl_bps . "\n";
	$prom .= "# HELP pfsense_speedtest_upload_bits_per_second Upload speed in bits per second\n";
	$prom .= "# TYPE pfsense_speedtest_upload_bits_per_second gauge\n";
	$prom .= "pfsense_speedtest_upload_bits_per_second{" . $labels . "} " . $ul_bps . "\n";
	$prom .= "# HELP pfsense_speedtest_ping_ms Idle latency in ms\n";
	$prom .= "# TYPE pfsense_speedtest_ping_ms gauge\n";
	$prom .= "pfsense_speedtest_ping_ms{" . $labels . "} " . $ping_ms . "\n";
	$prom .= "# HELP pfsense_speedtest_jitter_ms Idle jitter in ms\n";
	$prom .= "# TYPE pfsense_speedtest_jitter_ms gauge\n";
	$prom .= "pfsense_speedtest_jitter_ms{" . $labels . "} " . $jitter_ms . "\n";
	$prom .= "# HELP pfsense_speedtest_packet_loss_percent Packet loss percentage\n";
	$prom .= "# TYPE pfsense_speedtest_packet_loss_percent gauge\n";
	$prom .= "pfsense_speedtest_packet_loss_percent{" . $labels . "} " . $loss . "\n";
	$prom .= "# HELP pfsense_speedtest_last_run_timestamp_seconds Unix timestamp of last speedtest\n";
	$prom .= "# TYPE pfsense_speedtest_last_run_timestamp_seconds gauge\n";
	$prom .= "pfsense_speedtest_last_run_timestamp_seconds{" . $labels . "} " . $ts . "\n";

		$tmp_file = $prom_dir . "/speedtest_" . $proto . ".prom.tmp";
	$dst_file = $prom_dir . "/speedtest_" . $proto . ".prom";

	if (@file_put_contents($tmp_file, $prom) !== false) {
		@chmod($tmp_file, 0644);
		@rename($tmp_file, $dst_file);
	}

	$log_msg = sprintf(
		"proto=%s down=%sMbit up=%sMbit ping=%sms loss=%s%% server=%s(%d) url=%s",
		strtoupper($proto),
		$dl_mbit,
		$ul_mbit,
		$ping_ms,
		$loss,
		$srv_name,
		$srv_id,
		$res_url
	);
	@shell_exec("logger -t speedtest " . escapeshellarg($log_msg));
}

if (isset($_REQUEST['serverid']) && is_numeric($_REQUEST['serverid'])) {
	$server_id = (int)$_REQUEST['serverid'];
	$ipver = isset($_REQUEST['ipver']) ? $_REQUEST['ipver'] : 'auto';
	$exclude_id = (isset($_REQUEST['exclude_id']) && is_numeric($_REQUEST['exclude_id'])) ? (int)$_REQUEST['exclude_id'] : 0;

	$ip_flag = get_wan_bind_flag($ipver);
	if ($ip_flag === false) {
		@shell_exec("logger -t speedtest " . escapeshellarg("FAIL no valid " . strtoupper($ipver) . " on WAN"));
		echo json_encode(array("error" => "No valid " . strtoupper($ipver) . " address found on WAN interface."));
		exit;
	}

	$serverlist = shell_exec("timeout 20 speedtest -f json --servers --accept-license --accept-gdpr 2>/dev/null");
	$serverlistobj = json_decode($serverlist, true);

	if ($server_id === 0 && isset($serverlistobj['servers']) && is_array($serverlistobj['servers'])) {
		foreach ($serverlistobj['servers'] as $srv) {
			if (!isset($srv['id'])) {
				continue;
			}
			if ($exclude_id > 0 && (int)$srv['id'] === $exclude_id) {
				continue;
			}
			$cap = get_host_ip_support(isset($srv['host']) ? $srv['host'] : '');
			if ($ipver === 'ipv6' && !$cap['v6']) {
				continue;
			}
			if ($ipver === 'ipv4' && !$cap['v4']) {
				continue;
			}
			$server_id = (int)$srv['id'];
			break;
		}
	}


	if ($server_id === 0) {
		$results = shell_exec("timeout 45 speedtest -f json --selection-details --accept-license --accept-gdpr" . $ip_flag . " 2>/dev/null");
	} else {
		$results = shell_exec("timeout 45 speedtest -f json --server-id=" . $server_id . " --selection-details --accept-license --accept-gdpr" . $ip_flag . " 2>/dev/null");
	}

	$resultsobj = json_decode($results, true);

	if (is_array($resultsobj)) {
		if (isset($resultsobj['server']['host'])) {
			$cap_main = get_host_ip_support($resultsobj['server']['host']);
			$resultsobj['server']['ip_support'] = $cap_main['tag'];
		}

		if (isset($serverlistobj['servers']) && is_array($serverlistobj['servers'])) {
			$ping_cmd = ($ipver === 'ipv6') ? "ping6 -c 1 -W 1 " : (($ipver === 'ipv4') ? "ping -4 -c 1 -W 1 " : "ping -c 1 -W 1 ");
			foreach ($serverlistobj['servers'] as &$server) {
				$cap = get_host_ip_support(isset($server['host']) ? $server['host'] : '');
				$server['ip_support'] = $cap['tag'];
				if (($ipver === 'ipv6' && !$cap['v6']) || ($ipver === 'ipv4' && !$cap['v4'])) {
					$latency = "99998"; // Unsupported protocol
				} else {
					$safe_host = escapeshellarg($server['host']);
					$latency = shell_exec($ping_cmd . $safe_host . " 2>&1 | awk -F'/' 'END{ print (/^round-trip/? $5:\"99999\") }'");
				}
				$server = (object) array('latency' => (float)$latency, "server" => $server);
			}
			$resultsobj['serverSelection']['servers'] = $serverlistobj['servers'];
		}

		$results = json_encode($resultsobj);
		$config['widgets']['speedtest_result'] = $results;
		write_config("Save speedtest results");
		export_speedtest_telemetry($results);
		echo $results;
	} else {
		$srv_info = ($attempted_server > 0) ? " server=" . $attempted_server : " server=auto";
		@shell_exec("logger -t speedtest " . escapeshellarg("FAIL timeout or empty response (" . strtoupper($ipver) . ")" . $srv_info));
		echo json_encode(array("error" => "Speedtest failed or timed out (" . strtoupper($ipver) . $srv_info . ")."));
	}
} else {
	$results = isset($config['widgets']['speedtest_result']) ? $config['widgets']['speedtest_result'] : null;
	if (($results !== null) && (!is_object(json_decode($results)))) {
		$results = null;
	}
?>
<table class="table table-striped table-condensed">
	<thead>
		<tr>
			<th style="width: 33%;">Idle Latency <i class="fa fa-exchange"></i></th>
			<th style="width: 33%;">Download <i class="fa fa-download"></i></th>
			<th style="width: 34%;">Upload <i class="fa fa-upload"></i></th>
		</tr>
	</thead>
	<tbody>
		<tr>
			<td>
				<h4 id="speedtest-ping" style="margin: 2px 0;">N/A</h4>
				<div id="speedtest-ping-details" style="font-size: 0.85em; color: #777;">&nbsp;</div>
			</td>
			<td>
				<h4 id="speedtest-download" style="margin: 2px 0;">N/A</h4>
				<div id="speedtest-download-details" style="font-size: 0.85em; color: #777;">&nbsp;</div>
			</td>
			<td>
				<h4 id="speedtest-upload" style="margin: 2px 0;">N/A</h4>
				<div id="speedtest-upload-details" style="font-size: 0.85em; color: #777;">&nbsp;</div>
			</td>
		</tr>
		<tr>
			<td><strong>Packet Loss</strong></td>
			<td colspan="2" id="speedtest-packetloss">N/A</td>
		</tr>
		<tr>
			<td><strong>ISP / Route</strong></td>
			<td colspan="2" id="speedtest-isp">N/A</td>
		</tr>
		<tr>
			<td><strong>Protocol</strong></td>
			<td colspan="2">
				<select name="speedtest-ipver" id="speedtest-ipver" class="form-control input-sm" style="width: 100%;">
					<option value="auto" selected>Auto (Prefer IPv6)</option>
					<option value="ipv4">Force IPv4</option>
					<option value="ipv6">Force IPv6</option>
				</select>
			</td>
		</tr>
		<tr>
			<td><strong>Host</strong></td>
			<td colspan="2">
				<select name="speedtest-host" id="speedtest-host" class="form-control input-sm" style="width: 100%;">
					<option value="0">AUTOSELECT AND REFRESH CLOSEST SERVER LIST</option>
				</select>
			</td>
		</tr>
		<tr>
			<td colspan="3" id="speedtest-ts" style="font-size: 0.8em; color: #777;">&nbsp;</td>
		</tr>
	</tbody>
</table>
<a id="updspeed" href="#" class="fa fa-refresh" style="display: none;" title="Run Speedtest"></a>
<a id="Ookla" href="#" target="_blank" style="display: none;" title="View Result on Speedtest.net"> <i class="fa fa-external-link"></i></a>
<script type="text/javascript">
function format_bytes_mb(bytes) {
	if (bytes === undefined || bytes === null) return "";
	return (bytes / 1000000).toFixed(1) + " MB";
}

function update_result(results) {
	if (results != null && !results.error && results.ping && results.download && results.upload) {
		var date = new Date(results.timestamp);
		$("#speedtest-ts").html("Last run: " + date.toLocaleString('de-DE'));

		$("#speedtest-ping").html(results.ping.latency.toFixed(2) + " <small>ms</small>");
		var pingSub = new Array();
		if (results.ping.jitter !== undefined) pingSub.push("Jitter: " + results.ping.jitter.toFixed(2) + " ms");
		if (results.ping.low !== undefined && results.ping.high !== undefined) {
			pingSub.push("Low/High: " + results.ping.low.toFixed(2) + " / " + results.ping.high.toFixed(2) + " ms");
		}
		$("#speedtest-ping-details").html(pingSub.join("<br>"));

		$("#speedtest-download").html((results.download.bandwidth / 1000000 * 8).toFixed(2) + " <small>Mbps</small>");
		var dlSub = new Array();
		if (results.download.bytes !== undefined) dlSub.push("Data: " + format_bytes_mb(results.download.bytes));
		if (results.download.latency && results.download.latency.iqm !== undefined) {
			var dlLat = "Latency: " + results.download.latency.iqm.toFixed(2) + " ms";
			if (results.download.latency.jitter !== undefined) dlLat += " (J: " + results.download.latency.jitter.toFixed(2) + ")";
			dlSub.push(dlLat);
		}
		$("#speedtest-download-details").html(dlSub.join("<br>"));

		$("#speedtest-upload").html((results.upload.bandwidth / 1000000 * 8).toFixed(2) + " <small>Mbps</small>");
		var ulSub = new Array();
		if (results.upload.bytes !== undefined) ulSub.push("Data: " + format_bytes_mb(results.upload.bytes));
		if (results.upload.latency && results.upload.latency.iqm !== undefined) {
			var ulLat = "Latency: " + results.upload.latency.iqm.toFixed(2) + " ms";
			if (results.upload.latency.jitter !== undefined) ulLat += " (J: " + results.upload.latency.jitter.toFixed(2) + ")";
			ulSub.push(ulLat);
		}
		$("#speedtest-upload-details").html(ulSub.join("<br>"));

		var plText = (results.packetLoss !== undefined && results.packetLoss !== null)
			? Number(results.packetLoss).toFixed(1) + " %"
			: "N/A";
		$("#speedtest-packetloss").html(plText);

		var extIp = (results.interface && results.interface.externalIp) ? results.interface.externalIp : "";
		var srvIp = (results.server && results.server.ip) ? " &rarr; Server: " + results.server.ip : "";
		var ipVer = extIp.indexOf(':') !== -1 ? "IPv6" : "IPv4";
		var badgeColor = ipVer === "IPv6" ? "label-info" : "label-default";
		var ipBadge = extIp ? ' <span class="label ' + badgeColor + '">' + ipVer + '</span><br><small>' + extIp + srvIp + '</small>' : '';
		$("#speedtest-isp").html(results.isp + ipBadge);

		var hostSelect = $('#speedtest-host');
		var mainCap = results.server.ip_support ? " (" + results.server.ip_support + ")" : "";
		hostSelect.empty();
		hostSelect.append($('<option>', {
			value: results.server.id,
			text: results.server.name + " - " + results.server.location + mainCap + " (id: " + results.server.id + ", " + results.ping.latency.toFixed(2) + " ms)"
		}));
		hostSelect.append($('<option>', {
			value: 0,
			text: 'AUTOSELECT AND REFRESH CLOSEST SERVER LIST'
		}));
		hostSelect.val(results.server.id);

		if (results.serverSelection && Array.isArray(results.serverSelection.servers)) {
			var servers = results.serverSelection.servers;
			servers.sort(function(a, b) {
				if (typeof a.latency === "undefined" || typeof b.latency === "undefined") return 0;
				return a.latency - b.latency;
			});
			$.each(servers, function(i, server) {
				if (server.server && results.server.id !== server.server.id) {
					var capTag = server.server.ip_support ? " (" + server.server.ip_support + ")" : "";
					var latency;
					if (server.latency === 99998) {
						latency = "No IPv6/IPv4 support";
					} else if (server.latency === 99999) {
						latency = "Request timed out";
					} else {
						latency = server.latency.toFixed(2) + " ms";
					}
					hostSelect.append($('<option>', {
						value: server.server.id,
						text: server.server.name + " - " + server.server.location + capTag + " (id: " + server.server.id + ", " + latency + ")"
					}));
				}
			});
		}

		if (results.result && results.result.url) {
			$("#Ookla").attr("href", results.result.url).show();
		}
	} else {
		var errMsg = (results && results.error) ? results.error : "Speedtest failed";
		$("#speedtest-ts").html('<span style="color: #d9534f;"><strong>Error:</strong> ' + errMsg + '</span>');
		$("#speedtest-ping").html("N/A");
		$("#speedtest-ping-details").html("&nbsp;");
		$("#speedtest-download").html("N/A");
		$("#speedtest-download-details").html("&nbsp;");
		$("#speedtest-upload").html("N/A");
		$("#speedtest-upload-details").html("&nbsp;");
		$("#speedtest-packetloss").html("N/A");
		$("#speedtest-isp").html("N/A");
		if ($('#speedtest-host option').length === 0) {
			$('#speedtest-host').append($('<option>', {
				value: 0,
				text: 'AUTOSELECT AND REFRESH CLOSEST SERVER LIST'
			})).val(0);
		}
	}
}

function update_speedtest() {
	$('#updspeed').off("click").blur().addClass("fa-spin").click(function() {
		$('#updspeed').blur();
		return false;
	});
	$.ajax({
		type: 'POST',
		url: "/widgets/widgets/speedtest.widget.php",
		dataType: 'json',
		data: {
			serverid: $("#speedtest-host option:selected").val(),
			ipver: $("#speedtest-ipver option:selected").val()
		},
		success: function(data) {
			update_result(data);
		},
		error: function() {
			update_result(null);
		},
		complete: function() {
			$('#updspeed').off("click").removeClass("fa-spin").click(function() {
				update_speedtest();
				return false;
			});
		}
	});
}

events.push(function() {
	var target = $("#updspeed").closest(".panel").find(".widget-heading-icon");
	$("#Ookla").prependTo(target);
	$("#updspeed").prependTo(target).show();
	$('#updspeed').click(function() {
		update_speedtest();
		return false;
	});
	update_result(<?php echo ($results === null ? "null" : $results); ?>);
});
</script>
<?php } ?>
