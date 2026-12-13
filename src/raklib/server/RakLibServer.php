<?php

/*
 * RakLib network library
 *
 *
 * This project is not affiliated with Jenkins Software LLC nor RakNet.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 */

namespace raklib\server;


class RakLibServer extends \Thread{
    //跨线程队列水位:对端线程卡死/主线程长阻塞时队列无界积压会吃光内存。
    //数据包(ENCAPSULATED/RAW)超限丢弃(可靠包靠 RakNet 重传/会话超时收口),
    //控制包(开关会话/选项/封禁/停机)必须绕过水位,否则关机 join 死锁、会话表泄漏
    const MAX_QUEUE_PACKETS = 16384;

    protected $port;
    protected $interface;
    /** @var \ThreadedLogger */
    protected $logger;
    protected $loader;

    public $loadPaths;

    protected $shutdown;

    /** @var \Threaded */
    protected $externalQueue;
    /** @var \Threaded */
    protected $internalQueue;

	protected $mainPath;

	/**
	 * @param \ThreadedLogger $logger
	 * @param \ClassLoader    $loader
	 * @param int             $port
	 * @param string          $interface
	 *
	 * @throws \Throwable
	 */
    /** @var \raklib\server\SessionManager|null shim 模式下主线程持有的会话管理器 */
    private $shimSessionManager = null;

    public function __construct(\ThreadedLogger $logger, \ClassLoader $loader, $port, $interface = "0.0.0.0"){
        $this->port = (int) $port;
        if($port < 1 or $port > 65536){
            throw new \Exception("Invalid port range");
        }

        $this->interface = $interface;
        $this->logger = $logger;
        $this->loader = $loader;
        $loadPaths = [];
        $this->addDependency($loadPaths, new \ReflectionClass($logger));
        $this->addDependency($loadPaths, new \ReflectionClass($loader));
        $this->loadPaths = serialize(array_reverse($loadPaths));
        $this->shutdown = false;

        $this->externalQueue = new \Threaded;
        $this->internalQueue = new \Threaded;

	    if(\Phar::running(true) !== ""){
		    $this->mainPath = \Phar::running(true);
	    }else{
		    $this->mainPath = \getcwd() . DIRECTORY_SEPARATOR;
	    }

        if(!extension_loaded("pmmpthread") and !extension_loaded("pthreads")){
            //NTS shim:Thread::start() 是空操作,run() 永不执行 →
            //必须在主线程同步建 socket,否则 UDP 端口根本不监听,PE 客户端搜不到服
            $this->shimSessionManager = $this->initNetwork();
            $this->logger->notice("RakLib socket bound on " . $this->interface . ":" . $this->port . " (shim poll)");
        }else{
            $this->start();
        }
    }

    protected function addDependency(array &$loadPaths, \ReflectionClass $dep){
        if($dep->getFileName() !== false){
            $loadPaths[$dep->getName()] = $dep->getFileName();
        }

        if($dep->getParentClass() instanceof \ReflectionClass){
            $this->addDependency($loadPaths, $dep->getParentClass());
        }

        foreach($dep->getInterfaces() as $interface){
            $this->addDependency($loadPaths, $interface);
        }
    }

    public function isShutdown(){
        return $this->shutdown === true;
    }

    public function shutdown(){
        $this->shutdown = true;
    }

    public function getPort(){
        return $this->port;
    }

    public function getInterface(){
        return $this->interface;
    }

    /**
     * @return \ThreadedLogger
     */
    public function getLogger(){
        return $this->logger;
    }

    /**
     * @return \Threaded
     */
    public function getExternalQueue(){
        return $this->externalQueue;
    }

    /**
     * @return \Threaded
     */
    public function getInternalQueue(){
        return $this->internalQueue;
    }

    /** @var int 水位丢弃计数(双线程近似递增,仅诊断) */
    protected $droppedQueuePackets = 0;

    public function getDroppedQueuePackets(){
        return $this->droppedQueuePackets;
    }

    private function isDataPacket($str){
        if($str === "" or $str === null){
            return false;
        }
        $id = ord($str[0]);
        return $id === \raklib\RakLib::PACKET_ENCAPSULATED or $id === \raklib\RakLib::PACKET_RAW;
    }

    public function pushMainToThreadPacket($str){
        if($this->isDataPacket($str) and $this->internalQueue->count() >= self::MAX_QUEUE_PACKETS){
            ++$this->droppedQueuePackets;
            return;
        }
        $this->internalQueue[] = $str;
    }

    public function readMainToThreadPacket(){
        return $this->internalQueue->shift();
    }

    public function pushThreadToMainPacket($str){
        if($this->isDataPacket($str) and $this->externalQueue->count() >= self::MAX_QUEUE_PACKETS){
            ++$this->droppedQueuePackets;
            return;
        }
        $this->externalQueue[] = $str;
    }

    public function readThreadToMainPacket(){
        return $this->externalQueue->shift();
    }

	public function shutdownHandler(){
		if($this->shutdown !== true){
			$this->getLogger()->emergency("RakLib crashed!");
		}
	}

	public function errorHandler($errno, $errstr, $errfile, $errline, $context = null, $trace = null){ //PHP 8 不再传 $context,必须可选
		if(error_reporting() === 0){
			return false;
		}
		$errorConversion = [
			E_ERROR => "E_ERROR",
			E_WARNING => "E_WARNING",
			E_PARSE => "E_PARSE",
			E_NOTICE => "E_NOTICE",
			E_CORE_ERROR => "E_CORE_ERROR",
			E_CORE_WARNING => "E_CORE_WARNING",
			E_COMPILE_ERROR => "E_COMPILE_ERROR",
			E_COMPILE_WARNING => "E_COMPILE_WARNING",
			E_USER_ERROR => "E_USER_ERROR",
			E_USER_WARNING => "E_USER_WARNING",
			E_USER_NOTICE => "E_USER_NOTICE",
			E_RECOVERABLE_ERROR => "E_RECOVERABLE_ERROR",
			E_DEPRECATED => "E_DEPRECATED",
			E_USER_DEPRECATED => "E_USER_DEPRECATED",
		];
		$errno = isset($errorConversion[$errno]) ? $errorConversion[$errno] : $errno;
		if(($pos = strpos($errstr, "\n")) !== false){
			$errstr = substr($errstr, 0, $pos);
		}
		$oldFile = $errfile;
		$errfile = $this->cleanPath($errfile);

		$this->getLogger()->debug("An $errno error happened: \"$errstr\" in \"$errfile\" at line $errline");

		foreach(($trace = $this->getTrace($trace === null ? 3 : 0, $trace)) as $i => $line){
			$this->getLogger()->debug($line);
		}

		return true;
	}

	public function getTrace($start = 1, $trace = null){
		if($trace === null){
			if(function_exists("xdebug_get_function_stack")){
				$trace = array_reverse(xdebug_get_function_stack());
			}else{
				$e = new \Exception();
				$trace = $e->getTrace();
			}
		}

		$messages = [];
		$j = 0;
		for($i = (int) $start; isset($trace[$i]); ++$i, ++$j){
			$params = "";
			if(isset($trace[$i]["args"]) or isset($trace[$i]["params"])){
				if(isset($trace[$i]["args"])){
					$args = $trace[$i]["args"];
				}else{
					$args = $trace[$i]["params"];
				}
				foreach($args as $name => $value){
					$params .= (is_object($value) ? get_class($value) . " " . (method_exists($value, "__toString") ? $value->__toString() : "object") : gettype($value) . " " . @strval($value)) . ", ";
				}
			}
			$messages[] = "#$j " . (isset($trace[$i]["file"]) ? $this->cleanPath($trace[$i]["file"]) : "") . "(" . (isset($trace[$i]["line"]) ? $trace[$i]["line"] : "") . "): " . (isset($trace[$i]["class"]) ? $trace[$i]["class"] . (($trace[$i]["type"] === "dynamic" or $trace[$i]["type"] === "->") ? "->" : "::") : "") . $trace[$i]["function"] . "(" . substr($params, 0, -2) . ")";
		}

		return $messages;
	}

	public function cleanPath($path){
		return rtrim(str_replace(["\\", ".php", "phar://", rtrim(str_replace(["\\", "phar://"], ["/", ""], $this->mainPath), "/")], ["/", "", "", ""], $path), "/");
	}

    private function initNetwork() : SessionManager{
        //Load removed dependencies, can't use require_once()
        foreach(unserialize($this->loadPaths) as $name => $path){
            if(!class_exists($name, false) and !interface_exists($name, false)){
                require($path);
            }
        }
        $this->loader->register(true);

	    gc_enable();
	    error_reporting(-1);
	    ini_set("display_errors", 1);
	    ini_set("display_startup_errors", 1);

	    set_error_handler([$this, "errorHandler"], E_ALL);
	    register_shutdown_function([$this, "shutdownHandler"]);

        $socket = new UDPServerSocket($this->getLogger(), $this->port, $this->interface);
        return new SessionManager($this, $socket);
    }

    public function run() : void{
        //SessionManager 是普通对象,不能存进线程安全属性;它是本线程的局部生命周期
        $sessionManager = $this->initNetwork();
        $this->getLogger()->notice("RakLib socket bound on " . $this->interface . ":" . $this->port);
        $sessionManager->run();
    }

    /**
     * 关闭/开启端口校验(内网穿透场景下客户端上报的公网端口与服务端本地端口不同,
     * 关闭校验可避免握手被拒绝)
     */
    public function setPortChecking(bool $value){
        if($this->shimSessionManager !== null){
            $this->shimSessionManager->portChecking = $value;
        }
    }

    /**
     * shim 模式轮询入口:主循环每 tick 调用,非阻塞收取 UDP 包 + 推进会话
     */
    public function step(){
        if($this->shimSessionManager !== null and !$this->shutdown){
            $this->shimSessionManager->step();
        }
    }

}
