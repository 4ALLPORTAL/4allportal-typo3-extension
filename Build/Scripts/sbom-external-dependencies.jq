# Reduces a CycloneDX SBOM generated from composer.lock to what the release
# archive actually is: the extension itself plus its direct runtime requirements
# from composer.json, marked as external (provided by the consumer's TYPO3
# installation) with the accepted version range instead of a resolved version.
#
# Usage:
#   jq --slurpfile composer composer.json -f sbom-external-dependencies.jq full.cdx.json

def numeric: split(".") | map(tonumber);
def pad: (split(".") + ["0", "0"])[:3] | join(".");

# composer constraint term -> half-open interval {l, u}; anything unknown fails the build
def interval:
  gsub(" "; "")
  | if startswith("^") then
      .[1:] | pad
      | if numeric[0] == 0 then error("unsupported constraint: ^\(.)") else . end
      | {l: ., u: "\(numeric[0] + 1).0.0"}
    elif startswith(">=") then
      {l: (.[2:] | pad), u: null}
    else
      error("unsupported constraint: \(.)")
    end;

def vers:
  [split("||")[] | interval]
  | sort_by(.l | numeric)
  | reduce .[] as $i ([];
      if length > 0 and .[-1].u == $i.l then .[-1].u = $i.u else . + [$i] end)
  | map(">=\(.l)" + (if .u then "|<\(.u)" else "" end))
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

($composer[0].require | to_entries | map(external)) as $components
| .components = $components
| .dependencies = [{ref: .metadata.component["bom-ref"], dependsOn: ($components | map(.["bom-ref"]))}]
