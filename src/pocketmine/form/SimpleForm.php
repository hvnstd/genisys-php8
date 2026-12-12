<?php
namespace pocketmine\form;

class SimpleForm implements Form{
	private $title = "";
	private $content = "";
	/** @var array<int,array{text:string,image:?array}> */
	private $buttons = [];
	private $onSubmit;
	private $onClose;

	/** @param callable|null $onSubmit function($player, int $buttonIndex) */
	public function __construct($onSubmit = null, $onClose = null){
		$this->onSubmit = $onSubmit;
		$this->onClose = $onClose;
	}
	public function setTitle(string $title){ $this->title = $title; return $this; }
	public function getTitle() : string{ return $this->title; }
	public function setContent(string $content){ $this->content = $content; return $this; }
	public function getContent() : string{ return $this->content; }
	/** @param string $imageType "path"|"url"|"" */
	public function addButton(string $text, string $imageType = "", string $imagePath = ""){
		$this->buttons[] = ["text" => $text, "image" => $imageType === "" ? null : ["type" => $imageType, "data" => $imagePath]];
		return $this;
	}
	public function getButtons() : array{ return $this->buttons; }
	public function setOnSubmit($cb){ $this->onSubmit = $cb; return $this; }
	public function setOnClose($cb){ $this->onClose = $cb; return $this; }

	public function handleResponse($player, $data){
		if($data === null){
			if($this->onClose !== null) call_user_func($this->onClose, $player);
			return;
		}
		if(!is_int($data) or !isset($this->buttons[$data])) return;
		if($this->onSubmit !== null) call_user_func($this->onSubmit, $player, $data);
	}
	public function jsonSerialize() : array{
		$buttons = [];
		foreach($this->buttons as $b){
			$entry = ["text" => $b["text"]];
			if($b["image"] !== null) $entry["image"] = $b["image"];
			$buttons[] = $entry;
		}
		return ["type" => "form", "title" => $this->title, "content" => $this->content, "buttons" => $buttons];
	}
}
