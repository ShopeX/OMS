<?php
/**
 * 定义售后退货单常量
 * 
 * @author wangbiao@shopex.cn
 * @version 0.1
 */
class ome_reship_const
{
    //追回发货单标识
    const __REBACK_DELIVERY = 0x00000001;
    
    //追回发货单成功
    const __REBACK_SUCC = 0x00000002;
    
    //追回发货单失败
    const __REBACK_FAIL = 0x00000004;
    
    //货到付款订单
    const __ISCOD_ORDER = 0x00000008;
    
    //零秒退快递拦截
    const __ZERO_INTERCEPT = 0x00000010;
    
    //新退换货单标识
    const __NEW_EXCHANGE_REPAIR = 0x00000020;
    
    //平台退货
    const __PLATFORM_RESHIP = 0x00000040;

    //拦截入库
    const __LANJIE_RUKU = 0x00000080;

    //退货差异入库
    const __RESHIP_DIFF = 0x00000100;

    const __EDIT_RETURN_CODE = 0x00000200;
    const __EDIT_CHANGE_CODE = 0x00000400;
    const __YUANDANTUI = 0x00000800;
    
    const __QZ_REFUND_CODE = 0x80000;
    
    // 退回物流单号重复
    const __RETURN_LOGI_DUP = 0x00001000;

    // 实付相等自动审批未通过（应退与订单明细实付不一致，需人工审核）
    const __PAID_EQUAL_AUTO_BLOCK = 0x00002000;
    
    // 天猫【极速换货】
    const __TOPSPEED_EXCHANGE = 0x00004000;
    
    // 抖音【商家自取】
    const __BUSINESS_TAKE_EXPRESS = 0x00008000;
    
    // 京东引凤标识（仅用于 reship/return_product 的 flag_type，不打 bill_label）
    const __YINFENG = 0x00200000;
    
    //是否是新退换货单
    public function isNewExchange($flagType)
    {
        return $flagType & self::__NEW_EXCHANGE_REPAIR ? true : false;
    }

    public function getHtml($flag_type) {
        $ret = '';
        if($flag_type){
            if($flag_type & ome_reship_const::__REBACK_DELIVERY){
                $style = array('color'=>'#3E3E3E', 'msg'=>'追回发货单', 'flag'=>'追回入库');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            
            if($flag_type & ome_reship_const::__REBACK_FAIL){
                $style = array('color'=>'#ff0000', 'msg'=>'追回发货单失败', 'flag'=>'追回入库失败');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            
            if($flag_type & ome_reship_const::__ISCOD_ORDER){
                $style = array('color'=>'green', 'msg'=>'货到付款订单', 'flag'=>'货到付款');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
    
            if($flag_type & ome_reship_const::__NEW_EXCHANGE_REPAIR){
                $style = array('color'=>'#F18A50', 'msg'=>'新换货单', 'flag'=>'新换货单');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
    
            if($flag_type & ome_reship_const::__ZERO_INTERCEPT){
                $style = array('color'=>'#F183A0', 'msg'=>'零秒退快递拦截', 'flag'=>'零秒退拦截');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__LANJIE_RUKU){
                $style = array('color'=>'red', 'msg'=>'拦截入库', 'flag'=>'拦截入库');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__QZ_REFUND_CODE){
                $style = array('color'=>'#3E3E3E', 'msg'=>'强制退款', 'flag'=>'强制退款');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__RESHIP_DIFF){
                $style = array('color'=>'#BDB76B', 'msg'=>'退货差异入库', 'flag'=>'差异入库');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }

            if($flag_type & ome_reship_const::__EDIT_RETURN_CODE){
                $style = array('color'=>'LimeGreen', 'msg'=>'换转退', 'flag'=>'换转退');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__EDIT_CHANGE_CODE){
                $style = array('color'=>'#D2B48C', 'msg'=>'退转换', 'flag'=>'退转换');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__YUANDANTUI){
                $style = array('color'=>'#D2B48C', 'msg'=>'原单退', 'flag'=>'原单退');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__RETURN_LOGI_DUP){
                $style = array('color'=>'#9370DB', 'msg'=>'退回物流单号重复', 'flag'=>'物流重复');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            if($flag_type & ome_reship_const::__PAID_EQUAL_AUTO_BLOCK){
                $style = array('color'=>'#FF8C00', 'msg'=>'实付相等自动审批未通过，应退金额与订单实付不一致', 'flag'=>'实付不等');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            
            // 天猫【极速换货】
            if($flag_type & ome_reship_const::__TOPSPEED_EXCHANGE){
                $style = array('color'=>'#FFDEAD', 'msg'=>'天猫极速换货', 'flag'=>'极速换货');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            
            // 抖音【商家自取】
            if($flag_type & ome_reship_const::__BUSINESS_TAKE_EXPRESS){
                $style = array('color'=>'#FF83FA', 'msg'=>'商家自取', 'flag'=>'商家自取');
                $ret .= $this->getViewPanel($style['color'], $style['msg'], $style['flag']);
            }
            
            $ret = '<div style="overflow: auto;word-break: break-word;white-space: normal;width: 100%;flex-wrap: wrap;display: flex;">'.$ret.'</div>';
        }
        return $ret;
    }

    public function getViewPanel($color, $msg, $title)
    {
        $html =  sprintf("<span title='%s' style='filter: brightness(0.9) contrast(0.9);border:1px solid %s; color:%s;margin: 2px;padding: 0px 2px;border-radius: 5px;white-space: nowrap;'>%s</span>", $msg, $color, $color, $title);

        return $html;
    }
    
    public function getBoolType($filter) {
        $where = array();
        if($filter['in']) {
            $in = 0;
            foreach((array)$filter['in'] as $val) {
                $in = $in | $val;
            }
            $where[] = 'flag_type & ' . $in . ' = ' . $in;
        }
        if($filter['out']) {
            $out = 0;
            foreach((array)$filter['out'] as $val) {
                $out = $out | $val;
            }
            $where[] = '!(flag_type & ' . $out . ')';
        }
        if(empty($where)) {
            return array();
        }
        $sql = 'select flag_type from sdb_ome_reship where ' . implode(' and ', $where) . ' group by flag_type';
        $flagData = kernel::database()->select($sql);
        $flagStatus = array('-1');
        foreach($flagData as $val) {
            $flagStatus[] = $val['flag_type'];
        }
        return $flagStatus;
    }
}
