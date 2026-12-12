<?php
// 模拟 MCPE 客户端的 unconnected ping,验证 motd 响应
$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
if($sock === false){
	fwrite(STDERR, "socket_create failed\n");
	exit(1);
}
$magic = "\x00\xff\xff\x00\xfe\xfe\xfe\xfe\xfd\xfd\xfd\xfd\x12\x34\x56\x78";
$pingID = 12345;
// 0.14 raklib UNCONNECTED_PING: chr(0x01) + pingID(long) + magic
$payload = chr(0x01) . pack("N2", 0, $pingID) . $magic;
if(!socket_sendto($sock, $payload, strlen($payload), 0, "127.0.0.1", 27557)){
	fwrite(STDERR, "sendto failed: " . socket_strerror(socket_last_error()) . "\n");
	exit(1);
}
socket_set_option($sock, SOL_SOCKET, SO_RCVTIMEO, ["sec" => 3, "usec" => 0]);
$r = socket_recvfrom($sock, $buf, 65535, 0, $src, $sport);
if($r === false){
	fwrite(STDERR, "no pong within 3s\n");
	exit(2);
}
$id = ord($buf[0]);
echo "reply from $src:$sport len=$r id=0x" . str_pad(dechex($id), 2, "0", STR_PAD_LEFT) . "\n";
if($id === 0x1c){ // UNCONNECTED_PONG
	$off = 1;
	$off += 8; // pingID
	$off += 8; // serverID
	$off += 16; // magic
	$len = unpack("n", substr($buf, $off, 2))[1];
	$name = substr($buf, $off + 2, $len);
	echo "MOTD: " . $name . "\n";
	socket_close($sock);
	exit(0);
}else{
	fwrite(STDERR, "unexpected packet id 0x" . dechex($id) . "\n");
	socket_close($sock);
	exit(1);
}
