<?php
/*
 * DServerTask 2.0
 * @author MUedsa, PeratX
*/
namespace pocketmine\scheduler;

use pocketmine\Server;

class DServerTask extends AsyncTask{

	/** @var string serialize() 后的 serverList;ThreadSafe 属性不可存数组(pmmpthread 抛 NonThreadSafeValueError) */
	public $data;
	public $autotimes;
	/** @var string serialize() 后的 [players, maxPlayers] */
	public $re;

	public function __construct($data, $autotimes = 5){
		$this->data = serialize($data);
		$this->autotimes = $autotimes;
	}

	public function onRun(){
		$re = [0, 0];
		$list = unserialize($this->data);
		if(is_array($list)){
			foreach($list as $d){
				$data = $this->getInfo($d);
				$re[0] = $re[0] + $data[0];
				$re[1] = $re[1] + $data[1];
			}
		}
		$this->re = serialize($re);
	}


	public function getInfo($ds, $time = 1){
		$tmp = explode(":", (string) $ds);
		$ip = $tmp[0];
		$port = isset($tmp[1]) ? (int) $tmp[1] : 19132;
		$client = stream_socket_client("udp://" . $ip . ":" . $port, $errno, $errstr);    //非阻塞Socket
		if($client){
			stream_set_timeout($client, 1);
			$Handshake_to = "\xFE\xFD" . chr(9) . pack("N", 233);
			fwrite($client, $Handshake_to);
			$Handshake_re_1 = fread($client, 65535);
			if($Handshake_re_1 != ""){
				$Handshake_re = $this->decode($Handshake_re_1);
				$Status_to = "\xFE\xFD" . chr(0) . pack("N", 233) . pack("N", $Handshake_re["payload"]);
				fwrite($client, $Status_to);
				$Status_re_1 = fread($client, 65535);
				if($Status_re_1 != ""){
					$Status_re = $this->decode($Status_re_1);
					$ServerData = explode("\x00", $Status_re["payload"]);
					return [$ServerData[3], $ServerData[4]];
				}
			}
			fclose($client);
		}
		if($time < $this->autotimes){
			return $this->getInfo($ds, $time + 1);
		}elseif($time >= $this->autotimes) return [0, 0];
		return [0, 0];
	}

	public function onCompletion(Server $server){
		$re = is_string($this->re) ? unserialize($this->re) : null;
		if(!is_array($re)) return;
		if($re[0] > 0) $server->dserverPlayers = $re[0];
		if($re[1] > 0) $server->dserverAllPlayers = $re[1];
		//$server->getNetwork()->updateName();
	}

	public function decode($buffer){
		$redata = [];
		$redata["packetType"] = ord($buffer[0]);
		$redata["sessionID"] = unpack("N", substr($buffer, 1, 4))[1];
		$redata["payload"] = rtrim(substr($buffer, 5));
		return $redata;
	}

}