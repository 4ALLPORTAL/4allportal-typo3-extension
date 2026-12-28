#!/usr/bin/env bash
#
# Generates the CycloneDX SBOM of the release into Build/dist/ and validates it.
#
# The archive ships no third-party code: consumers resolve TYPO3 and its
# transitive dependencies in their own installation, so the SBOM lists only the
# direct runtime requirements as external components with the accepted version
# range (isExternal/versionRange need CycloneDX 1.7).
#
# Installs the CycloneDX plugin into the global Composer home; set COMPOSER_HOME
# to keep a local installation untouched.
#
# Usage:
#   Build/Scripts/generate-sbom.sh

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."

key=$(jq -er '.extra["typo3/cms"]["extension-key"]' composer.json)
version=$(jq -er .version composer.json)
sbom="Build/dist/${key}_${version}.cdx.json"
resolved=$(mktemp)
trap 'rm -f "$resolved"' EXIT
mkdir -p Build/dist

composer global config --no-interaction allow-plugins.cyclonedx/cyclonedx-php-composer true
composer global require --no-interaction --no-progress cyclonedx/cyclonedx-php-composer:6.2.0
composer CycloneDX:make-sbom --omit=dev --output-format=JSON --spec-version=1.7 \
  --validate --mc-version="$version" --output-file="$resolved"

jq --slurpfile composer composer.json -f Build/Scripts/sbom-external-dependencies.jq "$resolved" > "$sbom"

php -r '
  require $argv[1];
  $error = (new CycloneDX\Core\Validation\Validators\JsonStrictValidator(CycloneDX\Core\Spec\Version::v1dot7))
    ->validateString(file_get_contents($argv[2]));
  if ($error !== null) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
  }
' "$(composer global config home)/vendor/autoload.php" "$sbom"

echo "created $sbom"
