<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\V2\MediaFile;

use App\Http\Requests\Admin\V2\Common\AdminFormRequest;
use App\Support\MediaAssetTypes;
use finfo;
use Illuminate\Validation\Validator;

class StoreMediaFileRequest extends AdminFormRequest
{
    public function rules(): array
    {
        return [
            'page' => ['prohibited'],
            'page_size' => ['prohibited'],
            'pageSize' => ['prohibited'],
            'per_page' => ['prohibited'],
            'file' => ['required', 'file', 'mimetypes:'.implode(',', MediaAssetTypes::allowedMimeTypes()), 'max:102400'],
            'group' => ['nullable', 'string', 'max:50', 'alpha_dash:ascii'],
        ];
    }

    /**
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $file = $this->file('file');
                if (! $file?->isValid()) {
                    return;
                }

                $realPath = $file->getRealPath();
                if (! is_string($realPath) || $realPath === '') {
                    $validator->errors()->add('file', '无法读取上传文件');

                    return;
                }

                // 安全边界（fail-closed）：缺少 ext-fileinfo 时拒绝上传，严禁退化为仅按客户端扩展名信任。
                if (! class_exists(finfo::class)) {
                    $validator->errors()->add('file', '服务器未启用 fileinfo 扩展，无法校验上传文件真实类型');

                    return;
                }

                $realMime = (new finfo(FILEINFO_MIME_TYPE))->file($realPath);

                if (! is_string($realMime) || ! in_array($realMime, MediaAssetTypes::allowedMimeTypes(), true)) {
                    $validator->errors()->add('file', '文件真实类型不被允许');
                }
            },
        ];
    }
}
