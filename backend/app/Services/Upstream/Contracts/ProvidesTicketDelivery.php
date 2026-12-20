<?php

declare(strict_types=1);

namespace App\Services\Upstream\Contracts;

use App\Models\Supplier;

/**
 * 上游工单投递能力契约：由支持上游工单流转的驱动实现，避免业务编排层直接耦合具体插件类。
 */
interface ProvidesTicketDelivery
{
    /**
     * 获取上游工单部门列表。
     *
     * @return array<int, array{id: string, name: string, description: string}>
     */
    public function getTicketDepartments(Supplier $supplier, ?string $jwt = null): array;

    /**
     * 向指定上游 POST 工单相关端点（创建工单、同步回复等）。
     *
     * @param  array<string, mixed>|string  $payload
     * @param  array<int|string, string>  $headers
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function postTicketEndpoint(
        Supplier $supplier,
        string $uri,
        array|string $payload = [],
        ?string $jwt = null,
        array $headers = [],
        array $query = [],
    ): array;

    /**
     * 向已绑定上游主机注册工单回复下游回调地址。
     *
     * @return array<string, mixed>
     */
    public function registerTicketDownstreamCallback(
        Supplier $supplier,
        int $upstreamHostId,
        int $upstreamProductId,
        int $downstreamId,
        string $downstreamUrl,
        string $downstreamToken,
        ?string $jwt = null,
    ): array;

    /**
     * 上传工单附件到上游，返回上游保存的文件标识。
     */
    public function uploadTicketAttachment(Supplier $supplier, string $path): string;
}
