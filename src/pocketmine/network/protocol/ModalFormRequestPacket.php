<?php
namespace pocketmine\network\protocol;

/**
 * 现代 Bedrock 表单请求包(现代协议 0x64;本仓旧编号体系 +0x8e => 0xf2)。
 * MCPE 0.14.3 客户端不认识此包,Player::sendForm() 默认不发送它,
 * 走聊天降级;此包供将来支持表单的客户端/插件手动使用。
 * 线缆格式(现代):varuint formId + string formData(JSON)。
 * 本仓 BinaryStream 无 varint,string 为 short 长度前缀,故 formId 用
 * putInt、formData 用 putString,与现代格式不完全一致,接入真客户端时需改。
 */
class ModalFormRequestPacket extends DataPacket{
	const NETWORK_ID = Info::MODAL_FORM_REQUEST_PACKET;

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
