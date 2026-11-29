<?php

namespace App\Modules\Feed;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

final class FeedPage
{
    public function read(Builder $query, string $column, int $viewer, string $scope, int $size, ?string $cursor): array
    {
        if ($cursor !== null) {
            try {
                $data = json_decode(Crypt::decryptString($cursor), true);
            } catch (DecryptException) {
                $data = null;
            }

            if (($data['viewer'] ?? null) !== $viewer || ($data['scope'] ?? null) !== $scope
                || ! is_int($data['id'] ?? null) || $data['id'] < 1) {
                throw ValidationException::withMessages(['cursor' => 'The feed cursor is invalid.']);
            }
            $query->where($column, '<', $data['id']);
        }

        $rows = $query->orderByDesc($column)->limit($size + 1)->get();
        $items = $rows->take($size);

        return [
            'items' => $items,
            'next_cursor' => $rows->count() > $size
                ? Crypt::encryptString(json_encode(['viewer' => $viewer, 'scope' => $scope, 'id' => $items->last()->id], JSON_THROW_ON_ERROR))
                : null,
        ];
    }
}
