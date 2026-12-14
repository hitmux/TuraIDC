<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use InvalidArgumentException;
use RuntimeException;

/**
 * NIST FIPS 205 SLH-DSA-SHA2-128f 纯哈希后量子数字签名实现。
 *
 * 算法完全基于密码学哈希函数 SHA-256（无格密码假设、无状态），
 * 参数严格遵循 FIPS 205 Table 2 (SLH-DSA-SHA2-128f)：
 * - n = 16, h = 66, d = 22, h' = 3, a = 6, k = 33, lg_w = 4, m = 34
 * - 公钥 32 字节（PK.seed || PK.root）
 * - 私钥 64 字节（SK.seed || SK.prf || PK.seed || PK.root）
 * - 签名 17088 字节（R || SIG_FORS || SIG_HT）
 *
 * 采用 Pure SLH-DSA 域分隔（FIPS 205 Algorithms 22 / 24）：
 * M' = 0x00 || len(ctx) || ctx || M，与 OpenSSL 3.5 SLH-DSA-SHA2-128f 逐字节互通。
 */
final class SlhDsaSha2128f
{
    public const ALGORITHM = 'SLH-DSA-SHA2-128f';

    public const N = 16;

    public const H = 66;

    public const D = 22;

    public const HP = 3;

    public const A = 6;

    public const K = 33;

    public const W = 16;

    public const LG_W = 4;

    public const LEN1 = 32;

    public const LEN2 = 3;

    public const LEN = 35;

    public const M = 34;

    public const PUBLIC_KEY_BYTES = 32;

    public const SECRET_KEY_BYTES = 64;

    public const SIGNATURE_BYTES = 17088;

    private const ADRS_WOTS_HASH = 0;

    private const ADRS_WOTS_PK = 1;

    private const ADRS_TREE = 2;

    private const ADRS_FORS_TREE = 3;

    private const ADRS_FORS_ROOTS = 4;

    private const ADRS_WOTS_PRF = 5;

    private const ADRS_FORS_PRF = 6;

    private const SHA256_PAD_ZEROS = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
        ."\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
        ."\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    /**
     * 生成 SLH-DSA-SHA2-128f 密钥对（FIPS 205 Algorithm 18 & 21）。
     *
     * @param  string|null  $seed  可选 48 字节确定性种子（SK.seed || SK.prf || PK.seed）
     * @return array{public_key: string, secret_key: string}
     */
    public static function generateKeyPair(?string $seed = null): array
    {
        self::assert64BitRuntime();

        if ($seed === null) {
            $seed = random_bytes(self::N * 3);
        } elseif (strlen($seed) !== self::N * 3) {
            throw new InvalidArgumentException('SLH-DSA-SHA2-128f 种子长度必须为 48 字节');
        }

        $skSeed = substr($seed, 0, self::N);
        $skPrf = substr($seed, self::N, self::N);
        $pkSeed = substr($seed, self::N * 2, self::N);
        $pkSeedPadded = $pkSeed.self::SHA256_PAD_ZEROS;

        $pkRoot = self::xmssNode($skSeed, 0, self::HP, $pkSeedPadded, self::D - 1, 0);
        $publicKey = $pkSeed.$pkRoot;
        $secretKey = $skSeed.$skPrf.$publicKey;

        return [
            'public_key' => $publicKey,
            'secret_key' => $secretKey,
        ];
    }

    /**
     * 从 64 字节私钥提取 32 字节公钥。
     */
    public static function publicKeyFromSecretKey(string $secretKey): string
    {
        if (strlen($secretKey) !== self::SECRET_KEY_BYTES) {
            throw new InvalidArgumentException('SLH-DSA-SHA2-128f 私钥长度必须为 64 字节');
        }

        return substr($secretKey, self::N * 2, self::PUBLIC_KEY_BYTES);
    }

    /**
     * Pure SLH-DSA-SHA2-128f 签名（FIPS 205 Algorithm 22 & 19）。
     *
     * @param  string  $context  可选域上下文字符串（最多 255 字节）
     * @param  string|null  $optRand  可选 16 字节随机化因子；null 时使用 random_bytes(16)
     */
    public static function sign(string $message, string $secretKey, string $context = '', ?string $optRand = null): string
    {
        self::assert64BitRuntime();

        if (strlen($secretKey) !== self::SECRET_KEY_BYTES) {
            throw new InvalidArgumentException('SLH-DSA-SHA2-128f 私钥长度必须为 64 字节');
        }
        if (strlen($context) > 255) {
            throw new InvalidArgumentException('SLH-DSA-SHA2-128f 上下文长度不能超过 255 字节');
        }
        if ($optRand !== null && strlen($optRand) !== self::N) {
            throw new InvalidArgumentException('SLH-DSA-SHA2-128f 随机化因子长度必须为 16 字节');
        }

        $skSeed = substr($secretKey, 0, self::N);
        $skPrf = substr($secretKey, self::N, self::N);
        $pkSeed = substr($secretKey, self::N * 2, self::N);
        $pkRoot = substr($secretKey, self::N * 3, self::N);
        $pkSeedPadded = $pkSeed.self::SHA256_PAD_ZEROS;

        $mPrime = "\x00".chr(strlen($context)).$context.$message;
        $addrnd = $optRand ?? random_bytes(self::N);

        // 1. 生成消息随机盐 R 与摘要
        $r = substr(hash_hmac('sha256', $addrnd.$mPrime, $skPrf, true), 0, self::N);
        $digest = self::hMsg($r, $pkSeed, $pkRoot, $mPrime);

        // 2. 拆分 FORS 摘要 md (25B)、树索引 idx_tree (63bit)、叶子索引 idx_leaf (3bit)
        $md = substr($digest, 0, 25);
        $idxTree = self::extractTreeIndex(substr($digest, 25, 8));
        $idxLeaf = ord($digest[33]) & 0x07;

        // 3. FORS 签名并恢复 FORS 公钥
        $sigFors = self::forsSign($md, $skSeed, $pkSeedPadded, $idxTree, $idxLeaf);
        $pkFors = self::forsPkFromSig($sigFors, $md, $pkSeedPadded, $idxTree, $idxLeaf);

        // 4. Hypertree 签名
        $sigHt = self::htSign($pkFors, $skSeed, $pkSeedPadded, $idxTree, $idxLeaf);

        return $r.$sigFors.$sigHt;
    }

    /**
     * Pure SLH-DSA-SHA2-128f 验签（FIPS 205 Algorithm 24 & 20）。
     */
    public static function verify(string $message, string $signature, string $publicKey, string $context = ''): bool
    {
        self::assert64BitRuntime();

        if (
            strlen($publicKey) !== self::PUBLIC_KEY_BYTES
            || strlen($signature) !== self::SIGNATURE_BYTES
            || strlen($context) > 255
        ) {
            return false;
        }

        $pkSeed = substr($publicKey, 0, self::N);
        $pkRoot = substr($publicKey, self::N, self::N);
        $pkSeedPadded = $pkSeed.self::SHA256_PAD_ZEROS;

        $mPrime = "\x00".chr(strlen($context)).$context.$message;

        $r = substr($signature, 0, self::N);
        $forsSigLen = self::K * (1 + self::A) * self::N;
        $sigFors = substr($signature, self::N, $forsSigLen);
        $sigHt = substr($signature, self::N + $forsSigLen);

        $digest = self::hMsg($r, $pkSeed, $pkRoot, $mPrime);
        $md = substr($digest, 0, 25);
        $idxTree = self::extractTreeIndex(substr($digest, 25, 8));
        $idxLeaf = ord($digest[33]) & 0x07;

        $pkFors = self::forsPkFromSig($sigFors, $md, $pkSeedPadded, $idxTree, $idxLeaf);

        return self::htVerify($pkFors, $sigHt, $pkSeedPadded, $idxTree, $idxLeaf, $pkRoot);
    }

    /**
     * 校验 64 位整型运行环境：63 位树索引位移与 pack('J') 依赖 64 位 PHP。
     */
    private static function assert64BitRuntime(): void
    {
        if (PHP_INT_SIZE < 8) {
            throw new RuntimeException('SLH-DSA-SHA2-128f 需要 64 位 PHP 运行环境');
        }
    }

    /**
     * H_msg(R, PK.seed, PK.root, M') = MGF1-SHA-256(R || PK.seed || SHA-256(R || PK.seed || PK.root || M'), m).
     */
    private static function hMsg(string $r, string $pkSeed, string $pkRoot, string $mPrime): string
    {
        $inner = hash('sha256', $r.$pkSeed.$pkRoot.$mPrime, true);
        $seed = $r.$pkSeed.$inner;

        // m = 34 bytes -> 需要 2 个 32 字节 SHA-256 块（counter = 0, 1）
        $out = hash('sha256', $seed."\x00\x00\x00\x00", true)
            .hash('sha256', $seed."\x00\x00\x00\x01", true);

        return substr($out, 0, self::M);
    }

    /**
     * 从 8 字节大端整数取 mod 2^63（63-bit 非负整型）。
     */
    private static function extractTreeIndex(string $bytes8): int
    {
        /** @var array{1: int, 2: int} $parts */
        $parts = unpack('N2', $bytes8);

        return (($parts[1] & 0x7FFFFFFF) << 32) | $parts[2];
    }

    /**
     * 构造 22 字节压缩地址 ADRS^c（FIPS 205 Section 11.2.1）。
     */
    private static function adrsC(int $layer, int $tree, int $type, int $keyPair, int $word5, int $word6): string
    {
        return pack('CJCNNN', $layer, $tree, $type, $keyPair, $word5, $word6);
    }

    /**
     * SHA2-128 统一压缩哈希原语：Trunc_16(SHA-256(PK.seed || 0^48 || ADRS^c || input))。
     * 同时承担 PRF / F / H / T_l。
     */
    private static function tHash(string $pkSeedPadded, string $adrsC, string $input): string
    {
        return substr(hash('sha256', $pkSeedPadded.$adrsC.$input, true), 0, self::N);
    }

    /**
     * FIPS 205 Algorithm 5: chain(X, i, s, PK.seed, ADRS).
     */
    private static function wotsChain(
        string $x,
        int $start,
        int $steps,
        string $pkSeedPadded,
        int $layer,
        int $tree,
        int $keyPair,
        int $chainIndex,
    ): string {
        $tmp = $x;
        $prefix = $pkSeedPadded.pack('CJCNN', $layer, $tree, self::ADRS_WOTS_HASH, $keyPair, $chainIndex);
        $end = $start + $steps;
        for ($j = $start; $j < $end; $j++) {
            $tmp = substr(hash('sha256', $prefix.pack('N', $j).$tmp, true), 0, self::N);
        }

        return $tmp;
    }

    /**
     * 将 16 字节消息转换为 35 个 base-16 数值（含 3 个校验和数字）。
     *
     * @return list<int>
     */
    private static function wotsMessageDigits(string $msg16): array
    {
        $digits = [];
        $csum = 0;

        for ($i = 0; $i < self::N; $i++) {
            $byte = ord($msg16[$i]);
            $hi = $byte >> 4;
            $lo = $byte & 0x0F;
            $digits[] = $hi;
            $digits[] = $lo;
            $csum += (self::W - 1 - $hi) + (self::W - 1 - $lo);
        }

        // len2 = 3, lg_w = 4 -> 左移 4 bit 对齐字节边界后取高 3 个 nibble
        $digits[] = ($csum >> 8) & 0x0F;
        $digits[] = ($csum >> 4) & 0x0F;
        $digits[] = $csum & 0x0F;

        return $digits;
    }

    /**
     * FIPS 205 Algorithm 6: wots_pkGen.
     */
    private static function wotsPkGen(
        string $skSeed,
        string $pkSeedPadded,
        int $layer,
        int $tree,
        int $keyPair,
    ): string {
        $prfPrefix = $pkSeedPadded.pack('CJCN', $layer, $tree, self::ADRS_WOTS_PRF, $keyPair);
        $tmp = '';

        for ($i = 0; $i < self::LEN; $i++) {
            $sk = substr(hash('sha256', $prfPrefix.pack('NN', $i, 0).$skSeed, true), 0, self::N);
            $tmp .= self::wotsChain($sk, 0, self::W - 1, $pkSeedPadded, $layer, $tree, $keyPair, $i);
        }

        $pkAdrs = self::adrsC($layer, $tree, self::ADRS_WOTS_PK, $keyPair, 0, 0);

        return self::tHash($pkSeedPadded, $pkAdrs, $tmp);
    }

    /**
     * FIPS 205 Algorithm 7: wots_sign.
     */
    private static function wotsSign(
        string $msg16,
        string $skSeed,
        string $pkSeedPadded,
        int $layer,
        int $tree,
        int $keyPair,
    ): string {
        $digits = self::wotsMessageDigits($msg16);
        $prfPrefix = $pkSeedPadded.pack('CJCN', $layer, $tree, self::ADRS_WOTS_PRF, $keyPair);
        $sig = '';

        for ($i = 0; $i < self::LEN; $i++) {
            $sk = substr(hash('sha256', $prfPrefix.pack('NN', $i, 0).$skSeed, true), 0, self::N);
            $sig .= self::wotsChain($sk, 0, $digits[$i], $pkSeedPadded, $layer, $tree, $keyPair, $i);
        }

        return $sig;
    }

    /**
     * FIPS 205 Algorithm 8: wots_pkFromSig.
     */
    private static function wotsPkFromSig(
        string $sigWots,
        string $msg16,
        string $pkSeedPadded,
        int $layer,
        int $tree,
        int $keyPair,
    ): string {
        $digits = self::wotsMessageDigits($msg16);
        $tmp = '';

        for ($i = 0; $i < self::LEN; $i++) {
            $elem = substr($sigWots, $i * self::N, self::N);
            $d = $digits[$i];
            $tmp .= self::wotsChain($elem, $d, self::W - 1 - $d, $pkSeedPadded, $layer, $tree, $keyPair, $i);
        }

        $pkAdrs = self::adrsC($layer, $tree, self::ADRS_WOTS_PK, $keyPair, 0, 0);

        return self::tHash($pkSeedPadded, $pkAdrs, $tmp);
    }

    /**
     * FIPS 205 Algorithm 9: xmss_node.
     */
    private static function xmssNode(
        string $skSeed,
        int $index,
        int $height,
        string $pkSeedPadded,
        int $layer,
        int $tree,
    ): string {
        if ($height === 0) {
            return self::wotsPkGen($skSeed, $pkSeedPadded, $layer, $tree, $index);
        }

        $left = self::xmssNode($skSeed, $index * 2, $height - 1, $pkSeedPadded, $layer, $tree);
        $right = self::xmssNode($skSeed, $index * 2 + 1, $height - 1, $pkSeedPadded, $layer, $tree);
        $adrs = self::adrsC($layer, $tree, self::ADRS_TREE, 0, $height, $index);

        return self::tHash($pkSeedPadded, $adrs, $left.$right);
    }

    /**
     * FIPS 205 Algorithm 10: xmss_sign（针对 h'=3 一次构造全层叶子节点避免重复算子树）。
     */
    private static function xmssSign(
        string $msg16,
        string $skSeed,
        int $idx,
        string $pkSeedPadded,
        int $layer,
        int $tree,
    ): string {
        $sig = self::wotsSign($msg16, $skSeed, $pkSeedPadded, $layer, $tree, $idx);

        // h' = 3 -> 仅 8 个叶子，自底向上一次算出认证路径
        $nodes = [];
        $leafCount = 1 << self::HP;
        for ($i = 0; $i < $leafCount; $i++) {
            $nodes[$i] = self::wotsPkGen($skSeed, $pkSeedPadded, $layer, $tree, $i);
        }

        $auth = '';
        $curIdx = $idx;
        for ($h = 0; $h < self::HP; $h++) {
            $auth .= $nodes[$curIdx ^ 1];
            $nextNodes = [];
            $pairs = count($nodes) >> 1;
            for ($j = 0; $j < $pairs; $j++) {
                $adrs = self::adrsC($layer, $tree, self::ADRS_TREE, 0, $h + 1, $j);
                $nextNodes[$j] = self::tHash($pkSeedPadded, $adrs, $nodes[$j * 2].$nodes[$j * 2 + 1]);
            }
            $nodes = $nextNodes;
            $curIdx >>= 1;
        }

        return $sig.$auth;
    }

    /**
     * FIPS 205 Algorithm 11: xmss_pkFromSig.
     */
    private static function xmssPkFromSig(
        int $idx,
        string $sigXmss,
        string $msg16,
        string $pkSeedPadded,
        int $layer,
        int $tree,
    ): string {
        $wotsLen = self::LEN * self::N;
        $sigWots = substr($sigXmss, 0, $wotsLen);
        $auth = substr($sigXmss, $wotsLen);

        $node = self::wotsPkFromSig($sigWots, $msg16, $pkSeedPadded, $layer, $tree, $idx);
        $curIdx = $idx;

        for ($h = 0; $h < self::HP; $h++) {
            $sibling = substr($auth, $h * self::N, self::N);
            $parentIdx = $curIdx >> 1;
            $adrs = self::adrsC($layer, $tree, self::ADRS_TREE, 0, $h + 1, $parentIdx);
            $pair = ($curIdx & 1) === 0 ? $node.$sibling : $sibling.$node;
            $node = self::tHash($pkSeedPadded, $adrs, $pair);
            $curIdx = $parentIdx;
        }

        return $node;
    }

    /**
     * FIPS 205 Algorithm 12: ht_sign.
     */
    private static function htSign(
        string $msg16,
        string $skSeed,
        string $pkSeedPadded,
        int $idxTree,
        int $idxLeaf,
    ): string {
        $sigTmp = self::xmssSign($msg16, $skSeed, $idxLeaf, $pkSeedPadded, 0, $idxTree);
        $sigHt = $sigTmp;
        $root = self::xmssPkFromSig($idxLeaf, $sigTmp, $msg16, $pkSeedPadded, 0, $idxTree);

        $curTree = $idxTree;
        for ($j = 1; $j < self::D; $j++) {
            $curLeaf = $curTree & 0x07;
            $curTree >>= self::HP;
            $sigTmp = self::xmssSign($root, $skSeed, $curLeaf, $pkSeedPadded, $j, $curTree);
            $sigHt .= $sigTmp;
            if ($j < self::D - 1) {
                $root = self::xmssPkFromSig($curLeaf, $sigTmp, $root, $pkSeedPadded, $j, $curTree);
            }
        }

        return $sigHt;
    }

    /**
     * FIPS 205 Algorithm 13: ht_verify.
     */
    private static function htVerify(
        string $msg16,
        string $sigHt,
        string $pkSeedPadded,
        int $idxTree,
        int $idxLeaf,
        string $pkRoot,
    ): bool {
        $xmssSigLen = (self::LEN + self::HP) * self::N;
        $sigTmp = substr($sigHt, 0, $xmssSigLen);
        $node = self::xmssPkFromSig($idxLeaf, $sigTmp, $msg16, $pkSeedPadded, 0, $idxTree);

        $curTree = $idxTree;
        for ($j = 1; $j < self::D; $j++) {
            $curLeaf = $curTree & 0x07;
            $curTree >>= self::HP;
            $sigTmp = substr($sigHt, $j * $xmssSigLen, $xmssSigLen);
            $node = self::xmssPkFromSig($curLeaf, $sigTmp, $node, $pkSeedPadded, $j, $curTree);
        }

        return hash_equals($pkRoot, $node);
    }

    /**
     * FIPS 205 Algorithm 4: base_2^b(X, b=6, out_len=33)。
     *
     * @return list<int>
     */
    private static function forsIndices(string $md): array
    {
        $indices = [];
        $in = 0;
        $bits = 0;
        $total = 0;

        for ($out = 0; $out < self::K; $out++) {
            if ($bits === 0) {
                $total = ord($md[$in]);
                $in++;
                $bits += 8;
            }
            while ($bits < self::A) {
                $total = ($total << 8) | ord($md[$in]);
                $in++;
                $bits += 8;
            }
            $bits -= self::A;
            $indices[] = ($total >> $bits) & 0x3F;
        }

        return $indices;
    }

    /**
     * FIPS 205 Algorithm 16: fors_sign.
     */
    private static function forsSign(
        string $md,
        string $skSeed,
        string $pkSeedPadded,
        int $idxTree,
        int $idxLeaf,
    ): string {
        $indices = self::forsIndices($md);
        $sigFors = '';
        $leavesPerTree = 1 << self::A;
        $prfPrefix = $pkSeedPadded.pack('CJCNN', 0, $idxTree, self::ADRS_FORS_PRF, $idxLeaf, 0);
        $leafPrefix = $pkSeedPadded.pack('CJCNN', 0, $idxTree, self::ADRS_FORS_TREE, $idxLeaf, 0);

        for ($i = 0; $i < self::K; $i++) {
            $base = $i * $leavesPerTree;
            $target = $indices[$i];

            // FORS 私钥元素
            $skTarget = substr(hash('sha256', $prfPrefix.pack('N', $base + $target).$skSeed, true), 0, self::N);
            $sigFors .= $skTarget;

            // 自底向上一次构造该 FORS 树（64 叶子）以提取认证路径
            $nodes = [];
            for ($j = 0; $j < $leavesPerTree; $j++) {
                $idxPacked = pack('N', $base + $j);
                $sk = substr(hash('sha256', $prfPrefix.$idxPacked.$skSeed, true), 0, self::N);
                $nodes[$j] = substr(hash('sha256', $leafPrefix.$idxPacked.$sk, true), 0, self::N);
            }

            $cur = $target;
            $treeBase = $base;
            for ($h = 0; $h < self::A; $h++) {
                $sigFors .= $nodes[$cur ^ 1];
                $treeBase >>= 1;
                $nextNodes = [];
                $pairs = count($nodes) >> 1;
                for ($j = 0; $j < $pairs; $j++) {
                    $adrs = self::adrsC(0, $idxTree, self::ADRS_FORS_TREE, $idxLeaf, $h + 1, $treeBase + $j);
                    $nextNodes[$j] = self::tHash($pkSeedPadded, $adrs, $nodes[$j * 2].$nodes[$j * 2 + 1]);
                }
                $nodes = $nextNodes;
                $cur >>= 1;
            }
        }

        return $sigFors;
    }

    /**
     * FIPS 205 Algorithm 17: fors_pkFromSig.
     */
    private static function forsPkFromSig(
        string $sigFors,
        string $md,
        string $pkSeedPadded,
        int $idxTree,
        int $idxLeaf,
    ): string {
        $indices = self::forsIndices($md);
        $roots = '';
        $leavesPerTree = 1 << self::A;
        $entryBytes = (1 + self::A) * self::N;
        $leafPrefix = $pkSeedPadded.pack('CJCNN', 0, $idxTree, self::ADRS_FORS_TREE, $idxLeaf, 0);

        for ($i = 0; $i < self::K; $i++) {
            $offset = $i * $entryBytes;
            $sk = substr($sigFors, $offset, self::N);
            $nodeIdx = ($i * $leavesPerTree) + $indices[$i];
            $node = substr(hash('sha256', $leafPrefix.pack('N', $nodeIdx).$sk, true), 0, self::N);

            $curIdx = $indices[$i];
            for ($h = 0; $h < self::A; $h++) {
                $sibling = substr($sigFors, $offset + ($h + 1) * self::N, self::N);
                $nodeIdx >>= 1;
                $adrs = self::adrsC(0, $idxTree, self::ADRS_FORS_TREE, $idxLeaf, $h + 1, $nodeIdx);
                $pair = ($curIdx & 1) === 0 ? $node.$sibling : $sibling.$node;
                $node = self::tHash($pkSeedPadded, $adrs, $pair);
                $curIdx >>= 1;
            }

            $roots .= $node;
        }

        $rootsAdrs = self::adrsC(0, $idxTree, self::ADRS_FORS_ROOTS, $idxLeaf, 0, 0);

        return self::tHash($pkSeedPadded, $rootsAdrs, $roots);
    }
}
