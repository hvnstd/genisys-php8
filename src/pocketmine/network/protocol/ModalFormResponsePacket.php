<?php
namespace pocketmine\network\protocol;

/** 现代 Bedrock 表单响应包(现代 0x65;旧编号体系 0xf3)。formData 为 JSON 字符串,"null"=关闭。 */
class ModalFormResponsePacket extends DataPacket{
	const NETWORK_ID = Info::MODAL_FORM_RESPONSE_PACKET;

	public $formId;
	public $formData;

	public function decode(){
		$this->formId = $this->getInt();
		$this->formData = $this->getString();
	}
	public function encode(){
		$this->reset();
		$this->putInt($this->formId);
		$this->putString($this->formData);
	}
}
