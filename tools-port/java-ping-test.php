<?php
// 模拟 Java 1.19.2 客户端:handshake(next=1) + status request → 验证 JSON 响应
function varInt(int $v) : string{
	$o = "";
	while(true){
		if(($v & ~0x7f) === 0){ $o .= chr($v); return $o; }
		$o .= chr(($v & 0x7f) | 0x80);
		$v >>= 7;
	}
}

$sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
if(!socket_connect($sock, "127.0.0.1", 25565)){
	fwrite(STDERR, "connect failed\n");
	exit(1);
}
//handshake(0x00): protocol 760 (1.19.2), addr, port, next=1
$body = varInt(760) . varInt(strlen("127.0.0.1")) . "127.0.0.1" . pack("n", 25565) . varInt(1);
socket_write($sock, varInt(strlen($body)) . varInt(0) . $body);
//status request(0x00)
socket_write($sock, varInt(1) . varInt(0));

socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ["sec" => 3, "usec" => 0]);
$buf = "";
$ok = false;
while(true){
	$d = @socket_read($sock, 65536);
	if($d === false || $d === "") break;
	$buf .= $d;
	//解析:帧长 + id + varString
	$len = 0; $off = 0; $shift = 0;
	while($off < strlen($buf)){
		$b = ord($buf[$off]); $len |= ($b & 0x7f) << $shift; $off++; $shift += 7;
		if(($b & 0x80) === 0) break;
	}
	if(strlen($buf) < $off + $len) continue;
	$id = ord($buf[$off]);
	if($id !== 0x00){ fwrite(STDERR, "unexpected id 0x" . dechex($id) . "\n"); break; }
	$slen = 0; $sshift = 0; $p = $off + 1;
	while(true){
		$b = ord($buf[$p]); $slen |= ($b & 0x7f) << $sshift; $p++; $sshift += 7;
		if(($b & 0x80) === 0) break;
	}
	$json = substr($buf, $p, $slen);
	echo "STATUS JSON:\n" . $json . "\n";
	$ok = json_decode($json) !== null;
	break;
}
socket_close($sock);
if(!$ok){
	fwrite(STDERR, "no valid status response\n");
	exit(1);
}
exit(0);
