#!/usr/bin/env bash
# Frisches Blog für die Browser-Tests, wie nach dem Entpacken. Die eigenen Inhalte und Zugangsdaten des Projekts bleiben unberührt.
set -euo pipefail
cd "$(dirname "$0")/.."
site=$PWD/e2e/.site
rm -rf "$site"
mkdir -p "$site"
if [ -n "${PAKET:-}" ]; then # fertiges Paket prüfen (bin/release)
	cp -R "$PAKET/." "$site/"
else
	mkdir -p "$site"/{config,content/pages,storage,public}
	cp -R app themes modules version.json "$site/"
	cp config/site.php "$site/config/"
	cp -R public/index.php public/favicon.svg public/assets "$site/public/"
	mkdir "$site/public/uploads"
	rm -f "$site"/public/assets/eigen.*
	cp -R release/content/posts "$site/content/"
	ln -s "$PWD/vendor" "$site/vendor"
fi
cp -R modules/_beispiel "$site/modules/beispiel" # die Vorlage muss als echtes Modul laufen
mkdir "$site/modules/kaputt"
echo '<?php return 42;' > "$site/modules/kaputt/module.php"
mkdir "$site/modules/_pause" "$site/modules/stolpert"
echo '<?php return fn () => null;' > "$site/modules/_pause/module.php"
echo '<?php return fn ($hooks) => $hooks->on("footer", fn () => throw new RuntimeException("Absicht"));' > "$site/modules/stolpert/module.php"
mkdir "$site/bin"
cp bin/dev-router.php "$site/bin/"
cp -R e2e/content/. "$site/content/"
printf "<?php return ['url' => 'http://localhost:%s'];\n" "$PORT" > "$site/config/local.php"
cd "$site"
exec php -d upload_max_filesize=64M -d post_max_size=72M -S "localhost:$PORT" -t public bin/dev-router.php
