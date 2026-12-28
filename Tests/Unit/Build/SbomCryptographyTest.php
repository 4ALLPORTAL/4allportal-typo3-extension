<?php

declare(strict_types=1);

namespace Fourallportal\Fourallportalext\Tests\Unit\Build;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the maintained list of cryptography in the SBOM in step with the code.
 */
final class SbomCryptographyTest extends TestCase
{
    private const CRYPTO_CALL = '/(?<![\w$>:\\\\])\\\\?(hash|hash_(?!equals)\w+|openssl_\w+|sodium_\w+|md5\w*|sha1\w*|crypt|password_\w+|random_(?:bytes|int))\s*\(\s*(?:\'([^\']*)\')?/';
    private const TYPO3_CRYPTO_IMPORT = '/use TYPO3\\\\CMS\\\\Core\\\\Crypto\\\\(?:\w+\\\\)*(\w+)(?<!Exception);/';

    #[Test]
    public function listedCryptographyMatchesTheCode(): void
    {
        self::assertSame($this->usedInCode(), $this->listedInSbom());
    }

    /**
     * @return list<string>
     */
    private function usedInCode(): array
    {
        $root = dirname(__DIR__, 3);
        $usages = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/Classes', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = php_strip_whitespace($file->getPathname());
            $location = substr($file->getPathname(), strlen($root) + 1);
            preg_match_all(self::CRYPTO_CALL, $code, $calls, PREG_SET_ORDER);
            preg_match_all(self::TYPO3_CRYPTO_IMPORT, $code, $imports, PREG_SET_ORDER);

            foreach ([...$calls, ...$imports] as $match) {
                $usages[] = trim($location.' '.$match[1].' '.($match[2] ?? ''));
            }
        }

        return $this->normalize($usages);
    }

    /**
     * @return list<string>
     */
    private function listedInSbom(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__, 3).'/Build/sbom/cryptography.json');
        $usages = [];

        foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $component) {
            foreach ($component['evidence']['occurrences'] as $occurrence) {
                $usages[] = trim($occurrence['location'].' '.$occurrence['symbol'].' '.($occurrence['additionalContext'] ?? ''));
            }
        }

        return $this->normalize($usages);
    }

    /**
     * @param list<string> $usages
     *
     * @return list<string>
     */
    private function normalize(array $usages): array
    {
        $usages = array_values(array_unique($usages));
        sort($usages);

        return $usages;
    }
}
