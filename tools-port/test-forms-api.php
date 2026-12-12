<?php
//离线测试:表单 API 数据层(不依赖服务端)
require __DIR__ . "/../src/pocketmine/form/Form.php";
require __DIR__ . "/../src/pocketmine/form/SimpleForm.php";
require __DIR__ . "/../src/pocketmine/form/ModalForm.php";
require __DIR__ . "/../src/pocketmine/form/CustomForm.php";

use pocketmine\form\CustomForm;
use pocketmine\form\ModalForm;
use pocketmine\form\SimpleForm;

$fail = 0;
function check($name, $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond) ++$fail;
}

$got = null;
$form = (new SimpleForm(function($p, $i) use (&$got){ $got = $i; }))
	->setTitle("菜单")->setContent("选一个")->addButton("A")->addButton("B");
$form->handleResponse(null, 1);
check("SimpleForm 回调下标", $got === 1);
$form->handleResponse(null, 99);
check("SimpleForm 越界忽略", $got === 1);
$closed = false;
$form->setOnClose(function() use (&$closed){ $closed = true; });
$form->handleResponse(null, null);
check("SimpleForm 关闭回调", $closed);
$json = $form->jsonSerialize();
check("SimpleForm JSON", $json["type"] === "form" and count($json["buttons"]) === 2);

$got = null;
(new ModalForm(function($p, $v) use (&$got){ $got = $v; }))->handleResponse(null, true);
check("ModalForm 回调", $got === true);

$got = null;
$custom = (new CustomForm(function($p, $v) use (&$got){ $got = $v; }))
	->setTitle("设置")->addLabel("说明")->addInput("名字", "", "Steve")
	->addToggle("开关", true)->addSlider("音量", 0, 10, 1, 5)
	->addDropdown("模式", ["生存", "创造"], 0)->addStepSlider("难度", ["和平", "简单", "困难"], 1);
$custom->handleResponse(null, [null, "Alex", false, 99, 7, 2]);
check("CustomForm 校验钳制", $got === [null, "Alex", false, 10.0, 0, 2]);
check("parseChatAnswer toggle", CustomForm::parseChatAnswer(["type" => "toggle", "default" => false], "开") === [true, true]);
check("parseChatAnswer slider 步进", CustomForm::parseChatAnswer(
	["type" => "slider", "min" => 0, "max" => 10, "step" => 2, "default" => 0], "5") === [true, 6.0]);
check("parseChatAnswer dropdown 编号", CustomForm::parseChatAnswer(
	["type" => "dropdown", "options" => ["a", "b"], "default" => 0], "2") === [true, 1]);
check("parseChatAnswer 无效", CustomForm::parseChatAnswer(["type" => "toggle", "default" => false], "也许") === [false, null]);
$json = $custom->jsonSerialize();
check("CustomForm JSON", $json["type"] === "custom_form" and count($json["content"]) === 6);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
