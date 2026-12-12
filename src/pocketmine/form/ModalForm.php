<?php
namespace pocketmine\form;

class ModalForm implements Form{
	private $title = "";
	private $content = "";
	private $button1 = "Yes";
	private $button2 = "No";
	private $onSubmit;
	private $onClose;

	/** @param callable|null $onSubmit function($player, bool $button1Clicked) */
	public function __construct($onSubmit = null, $onClose = null){
		$this->onSubmit = $onSubmit;
		$this->onClose = $onClose;
	}
	public function setTitle(string $t){ $this->title = $t; return $this; }
	public function getTitle() : string{ return $this->title; }
	public function setContent(string $c){ $this->content = $c; return $this; }
	public function getContent() : string{ return $this->content; }
	public function setButton1(string $t){ $this->button1 = $t; return $this; }
	public function setButton2(string $t){ $this->button2 = $t; return $this; }
	public function getButton1() : string{ return $this->button1; }
	public function getButton2() : string{ return $this->button2; }
	public function setOnSubmit($cb){ $this->onSubmit = $cb; return $this; }
	public function setOnClose($cb){ $this->onClose = $cb; return $this; }

	public function handleResponse($player, $data){
		if($data === null){
			if($this->onClose !== null) call_user_func($this->onClose, $player);
			return;
		}
		if($this->onSubmit !== null) call_user_func($this->onSubmit, $player, (bool)$data);
	}
	public function jsonSerialize() : array{
		return ["type" => "modal", "title" => $this->title, "content" => $this->content,
			"button1" => $this->button1, "button2" => $this->button2];
	}
}
