<?php

declare(strict_types=1);

namespace Sejongtf\Converse\Synology\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Converse\Attachment;
use Laravel\Converse\Exceptions\DriverException;
use Throwable;

/**
 * Converse 첨부를 NAS 가 내려받을 수 있는 http(s) URL 로 바꾼다. Synology 는 파일을 직접 받지 않고
 * `file_url` 을 서버가 내려받아 게시한다.
 */
final class FileUrl
{
    /** NAS 가 file_url 을 내려받을 때까지 유효한 임시 URL 수명(분) */
    public const int TTL_MINUTES = 10;

    /**
     * 원격 URL 만 있는 첨부는 그 URL 을 그대로 쓴다. 디스크에 저장된 첨부는 그 디스크의 임시 URL 을,
     * 내용만 있는 첨부는 Converse 첨부 디스크에 올린 뒤 임시 URL 을 쓴다.
     *
     * @param  string  $directory  내용만 있는 첨부를 올릴 하위 디렉터리(드라이버 이름)
     */
    public static function for(Attachment $attachment, string $directory, int $ttlMinutes = self::TTL_MINUTES): string
    {
        if (! $attachment->isStored() && ! $attachment->hasContents() && Str::startsWith((string) $attachment->url(), ['http://', 'https://'])) {
            return (string) $attachment->url();
        }

        try {
            if ($attachment->isStored()) {
                $disk = $attachment->disk() ?? Attachment::defaultDisk();
                $path = (string) $attachment->path();
            } else {
                $disk = Attachment::defaultDisk();
                $path = trim((string) config('converse.attachments.path', 'converse/attachments'), '/')
                    .'/'.$directory.'/'.Str::uuid().'/'.$attachment->label();

                Storage::disk($disk)->put($path, $attachment->contents());
            }

            return Storage::disk($disk)->temporaryUrl($path, now()->addMinutes($ttlMinutes));
        } catch (Throwable $exception) {
            throw new DriverException("첨부 [{$attachment->label()}]의 URL 을 만들 수 없습니다. 첨부 디스크가 임시 URL 을 지원하고 NAS 에서 그 주소에 접속할 수 있는지 확인하세요.", 0, $exception);
        }
    }
}
