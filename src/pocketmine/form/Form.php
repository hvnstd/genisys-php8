<?php
namespace pocketmine\form;

/**
 * 表单接口(PMMP 风格)。
 *
 * 注意:MCPE 0.14.3(协议70)客户端没有原生表单 UI(ModalForm 是 1.2+
 * 现代协议 0x64/0x65 的东西,Info.php 里不存在)。因此 Player::sendForm()
 * 与 JavaSession::sendForm() 走聊天降级渲染(编号选项/可点击文本),
 * 回调语义与原生表单一致:$data 为 null 表示玩家关闭/取消/超时。
 * ModalFormRequestPacket/ResponsePacket 已按现代线缆格式实现并注册,
 * 若将来接入支持表单的客户端,响应会经同一 handleResponse 分发。
 */
interface Form{
	/**
	 * @param mixed $player Player(PE)或 JavaSession(Java 降级路径)
	 * @param mixed $data   SimpleForm:int 按钮下标;ModalForm:bool;
	 *                      CustomForm:array 元素值列表;null=关闭/取消/超时
	 */
	public function handleResponse($player, $data);
	/** 原生表单 JSON 结构(现代协议 formData 内容) */
	public function jsonSerialize() : array;
}
