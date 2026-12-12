<?php
namespace pocketmine\form;

/**
 * 自定义表单:标签/输入框/开关/滑杆/下拉/步进滑杆。
 * 聊天降级路径逐个元素提问(label 跳过),回答解析见 parseChatAnswer()。
 */
class CustomForm implements Form{
	private $title = "";
	/** @var array<int,array> */
	private $elements = [];
	private $onSubmit;
	private $onClose;

	/** @param callable|null $onSubmit function($player, array $values) values 与元素一一对应(label 为 null) */
	public function __construct($onSubmit = null, $onClose = null){
		$this->onSubmit = $onSubmit;
		$this->onClose = $onClose;
	}
	public function setTitle(string $t){ $this->title = $t; return $this; }
	public function getTitle() : string{ return $this->title; }
	public function getElements() : array{ return $this->elements; }
	public function setOnSubmit($cb){ $this->onSubmit = $cb; return $this; }
	public function setOnClose($cb){ $this->onClose = $cb; return $this; }

	public function addLabel(string $text){ $this->elements[] = ["type" => "label", "text" => $text]; return $this; }
	public function addInput(string $text, string $placeholder = "", string $default = ""){
		$this->elements[] = ["type" => "input", "text" => $text, "placeholder" => $placeholder, "default" => $default]; return $this;
	}
	public function addToggle(string $text, bool $default = false){
		$this->elements[] = ["type" => "toggle", "text" => $text, "default" => $default]; return $this;
	}
	public function addSlider(string $text, float $min, float $max, float $step = 1.0, ?float $default = null){
		$this->elements[] = ["type" => "slider", "text" => $text, "min" => $min, "max" => $max,
			"step" => $step, "default" => $default ?? $min]; return $this;
	}
	public function addDropdown(string $text, array $options, int $default = 0){
		$this->elements[] = ["type" => "dropdown", "text" => $text, "options" => array_values($options), "default" => $default]; return $this;
	}
	public function addStepSlider(string $text, array $steps, int $default = 0){
		$this->elements[] = ["type" => "step_slider", "text" => $text, "steps" => array_values($steps), "default" => $default]; return $this;
	}

	/**
	 * 聊天降级:解析玩家对某元素的文字回答。
	 * @return array{0:bool,1:mixed} [是否有效, 值];空回答取默认值
	 */
	public static function parseChatAnswer(array $element, string $answer) : array{
		$answer = trim($answer);
		switch($element["type"]){
			case "label":
				return [true, null];
			case "input":
				return [true, $answer === "" ? $element["default"] : $answer];
			case "toggle":
				if($answer === "") return [true, $element["default"]];
				$lower = strtolower($answer);
				if(in_array($lower, ["1", "true", "yes", "on", "开", "是"], true)) return [true, true];
				if(in_array($lower, ["0", "false", "no", "off", "关", "否"], true)) return [true, false];
				return [false, null];
			case "slider":
				if($answer === "") return [true, $element["default"]];
				if(!is_numeric($answer)) return [false, null];
				$v = max($element["min"], min($element["max"], (float)$answer));
				if($element["step"] > 0){
					$v = $element["min"] + round(($v - $element["min"]) / $element["step"]) * $element["step"];
					$v = max($element["min"], min($element["max"], $v));
				}
				return [true, $v];
			case "dropdown":
			case "step_slider":
				$options = $element["type"] === "dropdown" ? $element["options"] : $element["steps"];
				if($answer === "") return [true, $element["default"]];
				if(is_numeric($answer)){
					$i = (int)$answer - 1; //聊天里从 1 编号
					return isset($options[$i]) ? [true, $i] : [false, null];
				}
				foreach($options as $i => $opt){
					if(strcasecmp((string)$opt, $answer) === 0) return [true, $i];
				}
				return [false, null];
		}
		return [false, null];
	}

	public function handleResponse($player, $data){
		if($data === null){
			if($this->onClose !== null) call_user_func($this->onClose, $player);
			return;
		}
		if(!is_array($data)) return;
		//按元素类型校验/钳制,防客户端伪造越界值
		$values = [];
		foreach($this->elements as $i => $el){
			$v = $data[$i] ?? null;
			switch($el["type"]){
				case "label": $values[] = null; break;
				case "input": $values[] = is_string($v) ? substr($v, 0, 512) : $el["default"]; break;
				case "toggle": $values[] = is_bool($v) ? $v : $el["default"]; break;
				case "slider":
					$values[] = is_numeric($v) ? max($el["min"], min($el["max"], (float)$v)) : $el["default"]; break;
				case "dropdown":
				case "step_slider":
					$options = $el["type"] === "dropdown" ? $el["options"] : $el["steps"];
					$values[] = (is_int($v) and isset($options[$v])) ? $v : $el["default"]; break;
				default: $values[] = null;
			}
		}
		if($this->onSubmit !== null) call_user_func($this->onSubmit, $player, $values);
	}
	public function jsonSerialize() : array{
		return ["type" => "custom_form", "title" => $this->title, "content" => $this->elements];
	}
}
