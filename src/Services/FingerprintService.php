<?php

namespace KeyAgency\KaiPersonalize\Services;

/**
 * The one place that knows what a fingerprint_hash looks like.
 *
 * Four generations of values live in that column, and four places used to
 * reason about them with their own str_starts_with() or a length check. They
 * drifted: the merge guard only recognised temp_, so the sha256 values that
 * KaiTrack once produced were emptied by a merge and then left behind.
 *
 * | form              | length | meaning                                    |
 * |-------------------|--------|--------------------------------------------|
 * | temp_<session id> | 45     | server-side placeholder, no client yet     |
 * | <64 hex>          | 64     | legacy KaiTrack hash, had time() in it     |
 * | -30b01920 / 5c0bd4| 1-9    | legacy signed JS hash, unpadded            |
 * | fp2_<8 hex>       | 12     | normalised JS fingerprint                  |
 */
class FingerprintService
{
    /**
     * A placeholder rather than an identity: nothing here identifies a
     * returning visitor, so once its data has moved elsewhere the row is
     * worth nothing.
     */
    public function isProvisional(string $hash): bool
    {
        return str_starts_with($hash, 'temp_') || $this->isLegacyKaiTrackHash($hash);
    }

    /**
     * The bare sha256 that KaiTrack::generateTempFingerprint() produced. It
     * hashed ip + user agent + time(), so it differed every second and left a
     * throwaway visitor per page view.
     */
    public function isLegacyKaiTrackHash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1;
    }

    /** The unpadded, possibly negative output of the old simpleHash(). */
    public function isLegacyJsHash(string $hash): bool
    {
        return preg_match('/^-?[0-9a-f]{1,8}$/', $hash) === 1;
    }

    public function isFingerprint(string $hash): bool
    {
        return str_starts_with($hash, 'fp2_');
    }

    /**
     * Convert a legacy JS hash to its canonical form.
     *
     * simpleHash() returned a signed 32-bit int and called toString(16) on it,
     * so roughly half the values carried a minus sign and the length varied.
     * Two's complement over 32 bits is bijective, so this conversion loses
     * nothing: -30b01920 becomes fp2_cf4fe6e0, 5c0bd4 becomes fp2_005c0bd4.
     */
    public function canonicalize(string $hash): string
    {
        if (! $this->isLegacyJsHash($hash)) {
            return $hash;
        }

        $unsigned = str_starts_with($hash, '-')
            ? 0x100000000 - hexdec(substr($hash, 1))
            : hexdec($hash);

        return 'fp2_'.str_pad(dechex((int) $unsigned), 8, '0', STR_PAD_LEFT);
    }
}
