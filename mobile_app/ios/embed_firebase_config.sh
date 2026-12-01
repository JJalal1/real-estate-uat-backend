#!/bin/sh
set -eu

destination="${TARGET_BUILD_DIR}/${UNLOCALIZED_RESOURCES_FOLDER_PATH}/GoogleService-Info.plist"
source_file="${AQER_IOS_FIREBASE_PLIST:-}"

if [ -z "$source_file" ]; then
  rm -f "$destination"
  exit 0
fi

case "$source_file" in
  /*) ;;
  *) source_file="${SRCROOT}/$source_file" ;;
esac

if ! /usr/bin/plutil -lint -s "$source_file" ||
   [ "$(/usr/libexec/PlistBuddy -c 'Print :BUNDLE_ID' "$source_file" 2>/dev/null)" != "$PRODUCT_BUNDLE_IDENTIFIER" ]; then
  echo 'error: The iOS Firebase configuration must be a plist for this bundle identifier.' >&2
  exit 1
fi

mkdir -p "$(dirname "$destination")"
/usr/bin/install -m 644 "$source_file" "$destination"
