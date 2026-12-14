<?php
/**
 * Copyright 2012-2026 ShopeX
 * Licensed under the Apache License, Version 2.0
 *
 * SCRUM-8235 抖店不可寄件·商家自取公共能力
 * 识别：flag_type & __BUSINESS_TAKE_EXPRESS
 * 细节：extend_info.merchant_pickup_info（JSON merge）
 */
class ome_aftersale_merchantpickup
{
    /**
     * 从售后扩展字段解析商家自取对象
     *
     * @param mixed $extendField
     * @return array|null 对象不存在返回 null；存在则归一化字段
     */
    public function parseFromExtendField($extendField)
    {
        if (!is_array($extendField) || !isset($extendField['merchant_pickup_info'])) {
            return null;
        }

        $info = $extendField['merchant_pickup_info'];
        if (!is_array($info)) {
            return null;
        }

        return $this->normalizeFields($info);
    }

    /**
     * 归一化自取字段（内存态；落库走 flag_type + extend_info）
     *
     * @param array $info
     * @return array
     */
    public function normalizeFields(array $info)
    {
        $isPickup = !empty($info['is_merchant_pickup']) && $info['is_merchant_pickup'] !== 'false' && $info['is_merchant_pickup'] !== '0';

        return array(
            'is_merchant_pickup' => $isPickup ? 'true' : 'false',
            'pickup_stage' => isset($info['pickup_stage']) ? intval($info['pickup_stage']) : 0,
            'blocked_proof_success' => (!empty($info['blocked_proof_success']) && $info['blocked_proof_success'] !== 'false' && $info['blocked_proof_success'] !== '0') ? 'true' : 'false',
            'timeout_action' => isset($info['timeout_action']) ? intval($info['timeout_action']) : 0,
        );
    }

    /**
     * 单据是否已打商家自取标（仅认 flag_type 位）
     *
     * @param array|null $row return_product / reship 行
     * @return bool
     */
    public function isMarked($row)
    {
        if (!$row || !is_array($row)) {
            return false;
        }
        $flagType = isset($row['flag_type']) ? (int)$row['flag_type'] : 0;
        return ($flagType & ome_reship_const::__BUSINESS_TAKE_EXPRESS) ? true : false;
    }

    /**
     * 从行上的 extend_info 解出自取三元组（可叠加内存字段）
     *
     * @param array|null $row
     * @return array
     */
    public function extractPickupFromRow($row)
    {
        $result = array(
            'pickup_stage' => 0,
            'blocked_proof_success' => 'false',
            'timeout_action' => 0,
        );
        if (!$row || !is_array($row)) {
            return $result;
        }

        // 内存态已带归一化字段时优先
        if (isset($row['pickup_stage']) || isset($row['blocked_proof_success']) || isset($row['timeout_action'])) {
            $result['pickup_stage'] = isset($row['pickup_stage']) ? intval($row['pickup_stage']) : 0;
            $blocked = isset($row['blocked_proof_success']) ? $row['blocked_proof_success'] : 'false';
            $result['blocked_proof_success'] = ($blocked === 'true' || $blocked === true || $blocked === 1 || $blocked === '1') ? 'true' : 'false';
            $result['timeout_action'] = isset($row['timeout_action']) ? intval($row['timeout_action']) : 0;
            return $result;
        }

        $extend = $this->decodeExtendInfo(isset($row['extend_info']) ? $row['extend_info'] : '');
        if (empty($extend['merchant_pickup_info']) || !is_array($extend['merchant_pickup_info'])) {
            return $result;
        }
        $normalized = $this->normalizeFields($extend['merchant_pickup_info']);
        return array(
            'pickup_stage' => intval($normalized['pickup_stage']),
            'blocked_proof_success' => $normalized['blocked_proof_success'],
            'timeout_action' => intval($normalized['timeout_action']),
        );
    }

    /**
     * 平台状态是否为售后退货中（7）
     *
     * @param mixed $platformStatus
     * @return bool
     */
    public function isPlatformStatusReturning($platformStatus)
    {
        return (string)$platformStatus === '7';
    }

    /**
     * 上线前已是平台 7 且无自取标：后续即使报文带对象也不补写
     *
     * @param array|null $existing return_product 或 reship
     * @param array|null $pickupFields 本次解析的字段
     * @return bool true=跳过写入
     */
    public function shouldSkipBackfill($existing, $pickupFields)
    {
        if (!$pickupFields || ($pickupFields['is_merchant_pickup'] ?? 'false') !== 'true') {
            return true;
        }
        if (!$existing) {
            return false;
        }
        if ($this->isMarked($existing)) {
            return false;
        }
        $localPlatform = isset($existing['platform_status']) ? $existing['platform_status'] : '';
        return $this->isPlatformStatusReturning($localPlatform);
    }

    /**
     * 首次生成时可写入自取信息
     *
     * @param array|null $existing
     * @param array|null $pickupFields
     * @return bool
     */
    public function shouldWriteOnCreate($existing, $pickupFields)
    {
        if (!$pickupFields || ($pickupFields['is_merchant_pickup'] ?? 'false') !== 'true') {
            return false;
        }
        return !$this->shouldSkipBackfill($existing, $pickupFields);
    }

    /**
     * 已有自取标且平台仍为 7：仅更新阶段字段，不重建退货单
     *
     * @param array|null $existingReship
     * @param array|null $existingReturn
     * @param array|null $pickupFields
     * @param mixed $incomingPlatformStatus
     * @return bool
     */
    public function shouldUpdateStageOnly($existingReship, $existingReturn, $pickupFields, $incomingPlatformStatus)
    {
        if (!$pickupFields) {
            return false;
        }
        $row = $existingReship ?: $existingReturn;
        if (!$this->isMarked($row)) {
            return false;
        }
        $localPlatform = '';
        if ($existingReship && isset($existingReship['platform_status'])) {
            $localPlatform = $existingReship['platform_status'];
        } elseif ($existingReturn && isset($existingReturn['platform_status'])) {
            $localPlatform = $existingReturn['platform_status'];
        }
        // 本地或报文仍为 7 时允许阶段更新
        if (!$this->isPlatformStatusReturning($localPlatform) && !$this->isPlatformStatusReturning($incomingPlatformStatus)) {
            return false;
        }
        return true;
    }

    /**
     * 计算列表/详情展示用子状态文案
     *
     * @param array $row 需含 flag_type（或已 isMarked）及 stage 三元组 / extend_info / platform_status
     * @return string 空串表示不展示
     */
    public function resolveSubStatusLabel($row)
    {
        // 优先认 flag_type；finder 已解码时可传 is_merchant_pickup=true
        $marked = $this->isMarked($row);
        if (!$marked) {
            $v = isset($row['is_merchant_pickup']) ? $row['is_merchant_pickup'] : '';
            $marked = ($v === 'true' || $v === true || $v === 1 || $v === '1');
        }
        if (!$marked) {
            return '';
        }

        $pickup = $this->extractPickupFromRow($row);
        $stage = intval($pickup['pickup_stage']);
        if ($stage <= 0) {
            return '';
        }
        $platform = isset($row['platform_status']) ? (string)$row['platform_status'] : '';
        $blockedOk = ($pickup['blocked_proof_success'] === 'true');
        $timeout = intval($pickup['timeout_action']);

        if ($stage === 1 && $platform === '7' && !$blockedOk && $timeout === 1) {
            return '待商家取件';
        }
        if ($stage === 2 && $platform === '7' && $blockedOk && $timeout === 2) {
            return '待买家反馈';
        }
        if ($stage === 3 && $platform === '11') {
            return '已取件，待商家收货';
        }
        if ($stage === 4) {
            return '已结束';
        }
        // 容错：stage 有值但组合不完整时按阶段兜底
        $fallback = array(
            1 => '待商家取件',
            2 => '待买家反馈',
            3 => '已取件，待商家收货',
            4 => '已结束',
        );
        return isset($fallback[$stage]) ? $fallback[$stage] : '';
    }

    /**
     * 是否京东一件代发（不走免地址）
     *
     * @param array $sdfOrReship
     * @return bool
     */
    public function isYjdfReship($sdfOrReship)
    {
        if (!$sdfOrReship || !is_array($sdfOrReship)) {
            return false;
        }
        if (isset($sdfOrReship['from_platform']) && $sdfOrReship['from_platform'] === 'yjdf') {
            return true;
        }
        $branchId = 0;
        if (!empty($sdfOrReship['branch_id'])) {
            $branchId = intval($sdfOrReship['branch_id']);
        }
        if ($branchId <= 0) {
            return false;
        }
        $wmsType = kernel::single('ome_branch')->getNodetypBybranchId($branchId);
        return $wmsType === 'yjdf';
    }

    /**
     * 生成落库 patch：flag_type 位或 + extend_info JSON merge
     *
     * @param array|null $existingRow 现有行（含 flag_type / extend_info）
     * @param array $pickupFields normalizeFields 结果
     * @return array 可直接 update/insert 的字段
     */
    public function toPersistPatch($existingRow, array $pickupFields)
    {
        $existingFlag = 0;
        $existingExtend = '';
        if (is_array($existingRow)) {
            $existingFlag = isset($existingRow['flag_type']) ? (int)$existingRow['flag_type'] : 0;
            $existingExtend = isset($existingRow['extend_info']) ? $existingRow['extend_info'] : '';
        }

        $extend = $this->decodeExtendInfo($existingExtend);
        $extend['merchant_pickup_info'] = array(
            'pickup_stage' => intval($pickupFields['pickup_stage'] ?? 0),
            'blocked_proof_success' => (($pickupFields['blocked_proof_success'] ?? 'false') === 'true'),
            'timeout_action' => intval($pickupFields['timeout_action'] ?? 0),
        );

        return array(
            'flag_type' => $existingFlag | ome_reship_const::__BUSINESS_TAKE_EXPRESS,
            'extend_info' => json_encode($extend, JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * @deprecated 兼容旧调用名，等价 toPersistPatch
     * @param array $pickupFields
     * @return array
     */
    public function toDbColumns(array $pickupFields)
    {
        return $this->toPersistPatch(null, $pickupFields);
    }

    /**
     * decode extend_info text → array
     *
     * @param mixed $extendInfo
     * @return array
     */
    public function decodeExtendInfo($extendInfo)
    {
        if (is_array($extendInfo)) {
            return $extendInfo;
        }
        if ($extendInfo === null || $extendInfo === '') {
            return array();
        }
        $decoded = json_decode((string)$extendInfo, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * 保存退回物流后尝试确认已取件（失败只记日志，不改本地平台状态，不自动重试）
     *
     * @param int $reshipId
     * @return bool
     */
    public function confirmPickupAfterLogisticsSaved($reshipId)
    {
        $reshipId = intval($reshipId);
        if ($reshipId <= 0) {
            return false;
        }
        $reshipObj = app::get('ome')->model('reship');
        $operLogObj = app::get('ome')->model('operation_log');
        $reship = $reshipObj->dump(array('reship_id' => $reshipId), '*');
        if (!$reship || !$this->isMarked($reship)) {
            return false;
        }
        if (!$this->isPlatformStatusReturning($reship['platform_status'])) {
            // 已是 11 等状态不再调用
            return false;
        }
        $companyName = trim((string)$reship['return_logi_name']);
        $trackingNo = trim((string)$reship['return_logi_no']);
        if ($companyName === '' || $trackingNo === '') {
            return false;
        }

        $companyCode = '';
        $sql = "SELECT corp_id,type FROM sdb_ome_dly_corp WHERE name='" . addslashes($companyName) . "' OR type='" . addslashes($companyName) . "'";
        $corpInfo = $reshipObj->db->selectrow($sql);
        if ($corpInfo && !empty($corpInfo['type'])) {
            $companyCode = $corpInfo['type'];
        }
        if ($companyCode === '') {
            $operLogObj->write_log('reship@ome', $reshipId, '商家自取确认已取件失败：无法解析物流公司编码');
            return false;
        }

        $returnBn = '';
        $orderBn = '';
        if (!empty($reship['return_id'])) {
            $returnInfo = app::get('ome')->model('return_product')->dump(
                array('return_id' => $reship['return_id']),
                'return_bn,order_id'
            );
            if ($returnInfo) {
                $returnBn = $returnInfo['return_bn'];
                if (!empty($returnInfo['order_id'])) {
                    $order = app::get('ome')->model('orders')->dump(array('order_id' => $returnInfo['order_id']), 'order_bn');
                    $orderBn = $order ? $order['order_bn'] : '';
                }
            }
        }
        if ($returnBn === '') {
            $operLogObj->write_log('reship@ome', $reshipId, '商家自取确认已取件失败：缺少售后单号');
            return false;
        }

        $result = kernel::single('erpapi_router_request')
            ->set('shop', $reship['shop_id'])
            ->aftersale_fillLogistics(array(
                'aftersale_id' => $returnBn,
                'company_code' => $companyCode,
                'tracking_no' => $trackingNo,
                'order_bn' => $orderBn,
            ));

        if (is_array($result) && isset($result['rsp']) && $result['rsp'] == 'fail') {
            $msg = isset($result['msg']) ? $result['msg'] : '未知错误';
            $operLogObj->write_log('reship@ome', $reshipId, '商家自取确认已取件回传失败：' . $msg);
            return false;
        }
        $operLogObj->write_log('reship@ome', $reshipId, '商家自取确认已取件已回传平台（本地不改平台状态）');
        return true;
    }

    /**
     * 创建/更新时合并商家自取 flag_type + extend_info（跳过上线前平台 7 无标补写）
     *
     * @param array $data
     * @param array $sdf
     * @param array|null $existing
     */
    public function mergeOnWrite(&$data, $sdf, $existing)
    {
        if (empty($sdf['merchant_pickup_fields']) || !is_array($sdf['merchant_pickup_fields'])) {
            return;
        }

        if ($this->shouldSkipBackfill($existing, $sdf['merchant_pickup_fields'])) {
            return;
        }

        if (!$this->shouldWriteOnCreate($existing, $sdf['merchant_pickup_fields']) && !$this->isMarked($existing)) {
            return;
        }

        // 以 data 中已有 flag/extend 为基底，再 merge 已有行，避免冲掉其它标识或 Kepler 扩展
        $base = is_array($existing) ? $existing : array();
        if (isset($data['flag_type'])) {
            $base['flag_type'] = $data['flag_type'];
        }
        if (isset($data['extend_info'])) {
            $base['extend_info'] = $data['extend_info'];
        }

        $data = array_merge($data, $this->toPersistPatch($base, $sdf['merchant_pickup_fields']));
    }

    /**
     * 仅更新商家自取 flag_type + extend_info（及可选 platform_status），不重建退货单
     *
     * @param array $sdf
     * @param array $pickupFields
     * @param string $memo
     */
    public function updatePersistFields($sdf, $pickupFields, $memo = '商家自取字段更新')
    {
        if (!$pickupFields || !is_array($pickupFields)) {
            return;
        }

        $operateLog = app::get('ome')->model('operation_log');
        if (!empty($sdf['return_product']['return_id'])) {
            $cols = $this->toPersistPatch($sdf['return_product'], $pickupFields);
            if (!empty($sdf['platform_status'])) {
                $cols['platform_status'] = $sdf['platform_status'];
            }
            app::get('ome')->model('return_product')->update($cols, array('return_id' => $sdf['return_product']['return_id']));
            $operateLog->write_log('return@ome', $sdf['return_product']['return_id'], $memo);
        }

        if (!empty($sdf['reship']['reship_id'])) {
            $cols = $this->toPersistPatch($sdf['reship'], $pickupFields);
            if (!empty($sdf['platform_status'])) {
                $cols['platform_status'] = $sdf['platform_status'];
            }
            app::get('ome')->model('reship')->update($cols, array('reship_id' => $sdf['reship']['reship_id']));
            $operateLog->write_log('reship@ome', $sdf['reship']['reship_id'], $memo);
        }
    }
}
