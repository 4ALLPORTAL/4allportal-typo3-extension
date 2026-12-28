# Reduces a CycloneDX SBOM generated from composer.lock to what the release
# archive actually is: the extension itself plus its direct runtime requirements
# from composer.json, marked as external (provided by the consumer's TYPO3
# installation) with the accepted version range instead of a resolved version.
#
# Usage:
#   jq --slurpfile composer composer.json --slurpfile cryptography cryptography.json \
#     -f sbom-external-dependencies.jq full.cdx.json

def version:
  if test("^\\d+(\\.\\d+){0,2}$") then split(".") | map(tonumber) + [0, 0] | .[:3]
  else error("unsupported version: \(.)") end;

# composer constraint term -> half-open interval {l, u}; anything unknown fails the build
def interval:
  gsub("^ +| +$|(?<=>=) +"; "")
  | if . == "*" then
      {l: [0, 0, 0], u: [infinite]}
    elif startswith("^") then
      (.[1:] | version) as $l
      | if $l[0] == 0 then error("unsupported constraint: \(.)") else . end
      | {l: $l, u: [$l[0] + 1, 0, 0]}
    elif startswith(">=") then
      {l: (.[2:] | version), u: [infinite]}
    else
      error("unsupported constraint: \(.)")
    end;

def vers:
  [split("||")[] | interval]
  | sort_by(.l)
  | reduce .[] as $i ([];
      if length > 0 and $i.l <= .[-1].u then .[-1].u = ([.[-1].u, $i.u] | max) else . + [$i] end)
  | map(
      if . == {l: [0, 0, 0], u: [infinite]} then "*"
      else ">=\(.l | join("."))" + (if .u == [infinite] then "" else "|<\(.u | join("."))" end)
      end)
  | "vers:composer/" + join("|");

def external:
  .key as $name
  | (.value | vers) as $range
  | if $name | contains("/") then
      ($name | split("/")) as [$group, $short]
      | {type: "library", "bom-ref": "pkg:composer/\($name)", group: $group, name: $short,
         purl: "pkg:composer/\($name)"}
    else
      {type: "platform", "bom-ref": "composer-platform:\($name)", name: $name}
    end
  | . + {isExternal: true, versionRange: $range};

(($composer[0].require | to_entries | map(external)) + $cryptography[0]) as $components
| .components = $components
| .dependencies = [{ref: .metadata.component["bom-ref"], dependsOn: ($components | map(.["bom-ref"]))}]
