<?php

declare(strict_types=1);

namespace Fourallportal\Fourallportalext\Tests\Unit\Build;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SbomExternalDependenciesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function supportedConstraints(): iterable
    {
        yield 'adjacent' => ['^13.4 || ^14.0', '>=13.4.0|<15.0.0'];
        yield 'disjoint' => ['^14.4 || ^13.4', '>=13.4.0|<14.0.0|>=14.4.0|<15.0.0'];
        yield 'overlapping' => ['^8.2 || ^8.3', '>=8.2.0|<9.0.0'];
        yield 'contained in open-ended' => ['>=1.0 || ^3.0', '>=1.0.0'];
        yield 'open-ended extends bounded' => ['^8.2 || >=8.3', '>=8.2.0'];
        yield 'numeric order' => ['^10.0 || ^9.0', '>=9.0.0|<11.0.0'];
        yield 'optional whitespace' => [' >= 8.2  ||^9.0 ', '>=8.2.0'];
        yield 'any version' => ['*', '*'];
        yield 'any version absorbs others' => ['^3.0 || *', '*'];
    }

    #[Test]
    #[DataProvider('supportedConstraints')]
    public function constraintIsTranslatedToVersionRange(string $constraint, string $expected): void
    {
        [$exitCode, $output] = $this->transform($constraint);

        self::assertSame(0, $exitCode, $output);
        $sbom = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('vers:composer/'.$expected, $sbom['components'][0]['versionRange']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedConstraints(): iterable
    {
        yield 'tilde' => ['~13.4.0'];
        yield 'zero major' => ['^0.3'];
        yield 'conjunction' => ['>=8.2 <9'];
        yield 'conjunction without operator' => ['>=8.2 8.3'];
        yield 'four segments' => ['>=8.2.0.5'];
        yield 'pre-release' => ['>=8.2-beta1'];
        yield 'one unsupported alternative' => ['^13.4 || ~14.0'];
    }

    #[Test]
    #[DataProvider('unsupportedConstraints')]
    public function unsupportedConstraintFails(string $constraint): void
    {
        [$exitCode, $output] = $this->transform($constraint);

        self::assertNotSame(0, $exitCode);
        self::assertStringContainsString('unsupported', $output);
    }

    /**
     * @return array{int, string}
     */
    private function transform(string $constraint): array
    {
        $composer = json_encode([['require' => ['vendor/package' => $constraint]]], JSON_THROW_ON_ERROR);
        $script = dirname(__DIR__, 3).'/Build/Scripts/sbom-external-dependencies.jq';
        exec(sprintf('jq -n --argjson composer %s --argjson cryptography [[]] -f %s 2>&1', escapeshellarg($composer), escapeshellarg($script)), $lines, $exitCode);

        return [$exitCode, implode("\n", $lines)];
    }
}
