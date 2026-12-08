# Rapport d'analyse et d'optimisation des performances web — `/carousel` (*Galaxie Boissières*)

**Route ciblée :** `GET /carousel`  
**Stack technique :** PHP 8.4, Symfony 7.2, Doctrine ORM/DBAL, Tailwind CSS, Symfony AssetMapper, PostgreSQL  
**Contraintes de production :** VPS unique (2 cœurs CPU, 2 Go de RAM) hébergé au Canada (Amérique du Nord), s'adressant principalement à une clientèle francophone (« Bienvenue dans la Galaxie Boissières »), avec accès strictement limité au code source de l'application et à la base de données (aucun accès à l'administration du serveur).

---

## 1. Introduction : Pourquoi la performance web est critique

Pour une vitrine e-commerce d'instruments sur-mesure comme *Guitare Boissières*, la performance web conditionne directement la **visibilité, l'engagement des visiteurs et le chiffre d'affaires** :

1. **Taux de conversion et taux de rebond :** L'achat d'une guitare artisanale demande de la confiance et de la fluidité. Lorsqu'une page vitrine bloque pendant plusieurs dizaines de secondes ou laisse l'écran blanc, les visiteurs quittent le site avant même d'apercevoir le premier modèle. Au-delà de 3 secondes de chargement, le taux de rebond augmente fortement.
2. **Référencement naturel (SEO) et Core Web Vitals :** Google intègre les signaux **Core Web Vitals** — **LCP** (*Largest Contentful Paint*), **INP/TBT** (*Interaction to Next Paint / Total Blocking Time*) et **CLS** (*Cumulative Layout Shift*) — ainsi que l'indexabilité, l'adaptation mobile et les métadonnées dans son algorithme de classement. Une page lente et non optimisée explique directement l'absence de trafic organique (« peu ou pas de visiteurs »).
3. **Tenue en charge sur un VPS contraint (2 vCPU / 2 Go de RAM) :** Chaque requête SQL superflue, chaque hydratation d'entités ORM et chaque fichier statique servi par PHP consomment du temps CPU et de la mémoire vive. En cas d'afflux simultané de visiteurs, un serveur qui exécute des centaines de requêtes ou diffuse plusieurs centaines de mégaoctets par vue sature très rapidement.
4. **Amplification de la latence géographique (Canada → France) :** Le VPS étant situé en Amérique du Nord alors que la boutique vise des guitaristes francophones, chaque aller-retour réseau non mis en cache subit une latence transatlantique d'environ 100 à 150 ms (RTT). Réduire le nombre de requêtes, le poids transféré et activer la mise en cache HTTP devient donc indispensable.
5. **Sobriété numérique :** Transférer plus de 700 Mo de photos réflex brutes pour afficher une seule page dégrade l'expérience sur réseau mobile, consomme inutilement la bande passante et sollicite excessivement la batterie des terminaux clients.

---

## 2. Hypothèses : Ce qui dysfonctionne dans l'application

L'audit du code source, du dump SQL (`app/var/db.sql`), du dossier d'images (`app/assets/img/`) et des en-têtes HTTP met en évidence six causes principales qui se cumulent :

### H1 — Médias réflex bruts non optimisés (702,70 Mo sur `/carousel`)
- Le dossier `app/assets/img/` contient **230 fichiers** pour un total de **917,28 MiB** (dont 145 fichiers `.JPG` représentant 903,73 Mo, avec des clichés Sony ILCE-7M3 en `6000×4000 px` atteignant **18,39 Mo** pièce avec leurs métadonnées EXIF).
- Sur la route `/carousel`, le template `app/templates/carousel/index.html.twig` charge de manière synchrone et immédiate **121 images** réparties sur **21 sections de guitares** (`21 images principales = 150,65 Mo` + `100 miniatures = 552,05 Mo`, soit **702,70 Mo / 736 830 765 octets**).
- Les miniatures affichées à une hauteur CSS de `max-h-14` (**56 px**) téléchargent chacune des fichiers JPEG pleine résolution de 5 à 18 Mo.
- Aucune conversion WebP/AVIF, aucun attribut `srcset`/`sizes` et aucun `loading="lazy"` ne sont présents.

### H2 — Problème sévère de requêtes SQL en N+1 et absence d'index
- `App\Controller\CarouselController::index()` exécute `GalaxyRepository::findAll()`, puis boucle sur chaque guitare (`foreach ($galaxies as $galaxy)`) pour appeler `ModelesRepository::find()`, puis `ModelesFilesRepository::findBy()`, et enfin dans une boucle imbriquée (`foreach ($modelesFiles)`) appelle `DirectusFilesRepository::find()`.
- Pour les 21 guitares publiées et leurs 121 photos, cela génère **164 requêtes SQL par affichage de page** (`1 galaxy + 21 modeles + 21 modeles_files + 121 directus_files`).
- De plus, l'interrogation de la table `modeles` est totalement inutile (`galaxy.modele` correspond directement à `modeles_files.modeles_id`), toutes les requêtes font `SELECT *` sur des dizaines de colonnes inutilisées et hydratent plus de 163 entités Doctrine ORM en mémoire.
- Le schéma `app/var/db.sql` ne définit que les clés primaire (`pkey`) : **aucun index secondaire** n'existe sur `galaxy(status, sort)`, `galaxy(modele)`, `modeles_files(modeles_id)` ou `modeles_files(directus_files_id)`, imposant des parcours séquentiels (`Seq Scan`).

### H3 — Symfony AssetMapper scanne 917 MiB d'images et sert les médias via PHP
- Le template référence toutes les images via `{{ asset('img/' ~ ...) }}`, et `app/config/packages/asset_mapper.yaml` inclut tout `app/assets/`.
- En mode développement (et lors de la compilation), AssetMapper parcourt, calcule les empreintes et sert les 230 images brutes via le noyau PHP, ce qui bloque les processus PHP (notamment le serveur mono-thread `php -S`) et ralentit à la fois le HTML et le CSS.

### H4 — Absence totale de cache applicatif, de cache HTTP et de compression
- `CarouselController` renvoie les en-têtes par défaut `Cache-Control: no-cache, private`, sans `ETag`, sans `s-maxage` et sans gestion de requête conditionnelle `304 Not Modified`.
- Aucun pool `CacheInterface` ne met en cache la structure assemblée du carrousel : chaque visiteur relance les 164 requêtes SQL et l'assemblage complet.
- Les réponses textuelles ne sont pas compressées (`Content-Encoding: gzip` absent), envoyant `66 482 o` de HTML brut sur le réseau transatlantique.

### H5 — Lacunes Frontend, Core Web Vitals, Accessibilité et SEO
- **CLS et rendu :** les balises `<img>` n'ont ni `width` ni `height`, provoquant des décalages de mise en page lors du chargement ; les sections hors écran ne bénéficient pas de `content-visibility: auto`.
- **Découverte du LCP :** l'image principale de la première guitare ne possède ni `<link rel="preload">` ni `fetchpriority="high"`.
- **CSS non minifié :** `app/var/tailwind/app.built.css` pèse **13 015 octets** sans minification.
- **Fonctionnalité incomplète :** cliquer sur les miniatures ne déclenche aucune interaction permettant d'afficher la photo sélectionnée dans le cadre principal.
- **Accessibilité et SEO :** `app/templates/base.html.twig` ne déclare ni `lang="fr"`, ni `<meta name="viewport">`, ni `<meta name="description">` ; aucune des 121 balises `<img>` n'a d'attribut `alt` ; `<h2>` contient des balises `<p>` issues de `galaxy.title` (imbrication HTML invalide) ; et `app/public/robots.txt` est absent.

### H6 — Configuration par défaut en mode développement (`APP_ENV=dev`)
- Le fichier `app/.env.dist` configure `APP_ENV=dev`, ce qui active le WebProfiler, les vérifications de debug, la résolution dynamique d'AssetMapper et l'en-tête HTTP `X-Robots-Tag: noindex` (bloquant l'indexation par les moteurs de recherche).

---

## 3. Tests et mesures (état initial / Baseline)

### Méthodologie et outils utilisés
- **Lighthouse CLI** (Chrome headless, profil Mobile avec throttling par défaut et profil Desktop `--preset=desktop`, `--max-wait-for-load=120000`) pour mesurer les Core Web Vitals (`FCP`, `LCP`, `CLS`, `TBT`, `Speed Index`) et les scores par catégorie (`Performance`, `Accessibility`, `Best Practices`, `SEO`).
- **Mesures HTTP (`curl` et script Python `urllib`)** pour relever le TTFB, le temps total de transfert, les en-têtes HTTP, la taille sur le fil et la validation `304`.
- **Symfony Web Profiler** (panneaux `time`, `db`, `memory`) pour observer le nombre exact de requêtes SQL, le temps SQL, le temps d'initialisation Symfony et le pic mémoire PHP.
- **PostgreSQL `EXPLAIN (ANALYZE, BUFFERS)`** via `psql` pour inspecter les plans d'exécution réels.
- **Audit Python des fichiers et du dump SQL** pour mesurer avec précision le poids et le nombre de médias réellement servis sur `/carousel`.

> **Note sur l'environnement de test :** Les mesures ont été réalisées dans l'environnement Docker du projet (`php:8.4-apache` + `postgres` sur Docker Desktop Windows avec volumes montés) en lançant le serveur `php -S 0.0.0.0:8000 -t public/` tel que défini dans le `README.md`. Comme `php -S` est mono-thread et que les volumes montés Windows ajoutent une latence d'E/S sur le démarrage Symfony en mode `dev`, la comparaison avant/après est effectuée à environnement identique en mode `dev`, puis complétée par une mesure en mode `prod` (`APP_ENV=prod`, `APP_DEBUG=0`, assets compilés, autoloader optimisé).

### Métriques relevées avant optimisation (Baseline)

| Indicateur / Audit | Valeur initiale (Avant) | Preuve / Observations |
| --- | --- | --- |
| **Requêtes SQL par requête HTTP** | **164 requêtes** (`156,83 ms` SQL) | Symfony Profiler (`6aa080`) : 4 requêtes distinctes (`1` galaxy + `21` modeles + `21` modeles_files + `121` directus_files) |
| **Plan PostgreSQL (`modeles_files`)** | `Seq Scan` (`0,051 ms`, coût `0.00..5.05`) | 159 lignes filtrées séquentiellement sur 164 ; aucun index secondaire |
| **Poids total des images sur `/carousel`** | **702,70 Mo** (`736 830 765 o`) | 121 images chargées immédiatement : 21 principales (`150,65 Mo`) + 100 miniatures (`552,05 Mo`) |
| **TTFB / Temps total HTTP (`curl`)** | **16,99 s** (1er appel) / **11,37–13,45 s** (à chaud) | `php -S` bloqué par le scan AssetMapper (917 MiB) et les 164 requêtes SQL |
| **Livraison CSS (AssetMapper `dev`)** | **3,77 s** (`13 015 o` non minifié) | Servi via le noyau PHP ; CSS non minifié |
| **Taille HTML et compression** | **66 482 o** (non compressé) | Aucun `Content-Encoding: gzip` |
| **En-têtes de cache HTTP** | `Cache-Control: no-cache, private` | Pas d'`ETag`, pas de `s-maxage`, pas de `304`, présence de `X-Robots-Tag: noindex` |
| **Exécution / RAM (Symfony Profiler)** | `12 116 ms` à chaud (`96 095 ms` à froid) / `6–10 MiB` | Profils `8e3e51` (à chaud) et `6aa080` (à froid) |
| **Lighthouse Mobile — Performance** | **55 / 100** | `FCP : 73,6 s`, `LCP : 110,2 s`, `Speed Index : 99,9 s`, `CLS : 0,016`, `TBT : 0 ms` |
| **Lighthouse Mobile — Réseau** | **26 001 KiB** reçus (116/125 requêtes incomplètes) | Le délai `max-wait-for-load=120s` expire pendant que `php -S` tente de servir 702,7 Mo de `.JPG` |
| **Lighthouse Mobile — Acc / BP / SEO** | **72** / **100** / **42** | Échecs : `html-has-lang`, `image-alt`, `meta-description`, `is-crawlable`, `robots-txt`, `viewport-insight`, `unsized-images` |
| **Lighthouse Desktop** | **Erreur d'exécution : `NO_FCP`** | Le serveur mono-thread saturé dépasse le délai FCP avant le premier affichage |

Toutes nos hypothèses sont confirmées par les mesures : le scan AssetMapper + les 164 requêtes SQL portent le TTFB à ~12–14 s, et les 702,7 Mo d'images brutes bloquent littéralement le navigateur et le serveur.

---

## 4. Solutions de programmation immédiates implémentées

Toutes les corrections respectent strictement le périmètre imposé (code source applicatif et base de données uniquement, sans modification d'infrastructure serveur) :

### 4.1 Pipeline d'images WebP pré-optimisées et exclusion d'AssetMapper
- **Génération statique de variantes WebP (`app/public/img/{main-960,main-480,thumb}/`) :**
  - Conversion des **158 images uniques** référencées par `modeles_files` en trois variantes WebP (correction d'orientation EXIF, suppression des métadonnées EXIF, conservation du ratio, sans agrandissement) :
    - `main-960/<uuid>.webp` (max `960×1280`, qualité `80`)
    - `main-480/<uuid>.webp` (max `480×960`, qualité `78`)
    - `thumb/<uuid>.webp` (max `200×112`, qualité `75` — résolution 2× Retina pour une hauteur affichée de `56 px`)
  - L'ensemble des **474 fichiers WebP générés** ne pèse que **9,78 Mo** (`10 251 454 o`). Pour les **121 images affichées sur `/carousel`**, le poids total passe de **702,70 Mo** à **1,45 Mo** sur desktop (`1 280 824 o` en `main-960` + `237 590 o` en `thumb`) et **0,67 Mo** sur mobile (`468 480 o` en `main-480` + `237 590 o` en `thumb`).
  - Les dimensions exactes sont enregistrées dans `app/config/image_dimensions.json`.
- **Commande de maintenance reproductible (`app/src/Command/OptimizeImagesCommand.php`) :**
  - Ajout de la commande Symfony `php bin/console app:images:optimize [--force]` (utilisant GD `imagewebp` et la rotation EXIF) afin que l'équipe puisse régénérer les variantes WebP et `image_dimensions.json` lors de futurs ajouts au catalogue.
- **Exclusion d'AssetMapper (`app/config/packages/asset_mapper.yaml`) :**
  - Ajout de `excluded_patterns: ['*/img/*']` pour empêcher AssetMapper de scanner les 917 MiB d'images brutes, et service direct des WebP depuis `app/public/img/`.

### 4.2 Indexation PostgreSQL et requête SQL unique (suppression du N+1)
- **Indexation (`app/migrations/Version20261208000001.php`) :**
  - Création de 4 index B-tree : `idx_galaxy_status_sort`, `idx_galaxy_modele`, `idx_modeles_files_modeles_id` et `idx_modeles_files_directus_files_id`.
- **Requête unique DBAL (`app/src/Repository/GalaxyRepository.php`) :**
  - Remplacement de la boucle à 164 requêtes ORM par `GalaxyRepository::findCarouselItems()`, qui exécute **une seule requête SQL `INNER JOIN`** via DBAL entre `galaxy`, `modeles_files` et `directus_files` (en supprimant la jointure redondante sur `modeles`, en sélectionnant uniquement les 9 colonnes nécessaires, triées par `g.sort ASC NULLS LAST, CAST(mf.id AS INTEGER) ASC`).
  - Fusion des dimensions issues de `image_dimensions.json` et génération d'attributs `alt` propres en PHP sans hydrater d'entités ORM.

### 4.3 Cache applicatif, cache HTTP (`ETag` / `304`) et compression Gzip
- **Cache applicatif & validation HTTP (`app/src/Controller/CarouselController.php`) :**
  - Mise en cache des données du carrousel via `CacheInterface` (`carousel_items_v1`, TTL `3600 s`), réduisant les requêtes à chaud à **0 requête SQL**.
  - Ajout d'en-têtes de cache public (`Cache-Control: max-age=600, public, s-maxage=3600, stale-while-revalidate=86400`) et d'un `ETag` SHA-256 déterministe.
  - Appel à `$response->isNotModified($request)` **avant** le rendu Twig afin de renvoyer immédiatement une réponse `304 Not Modified` (corps `0 o`) lorsque l'`ETag` correspond.
- **Compression Gzip applicative (`app/src/EventSubscriber/CompressionSubscriber.php`) :**
  - Écouteur `KernelEvents::RESPONSE` (priorité `-256`) qui compresse les réponses texte `200 OK` (`> 1024 o`) avec `gzencode(..., 6)` si le client envoie `Accept-Encoding: gzip`, tout en ajoutant `Content-Encoding: gzip`, `Content-Length` et `Vary: Accept-Encoding`.

### 4.4 Frontend, Core Web Vitals, Accessibilité, SEO et CSS minifié
- **En-tête HTML et métadonnées (`app/templates/base.html.twig`) :**
  - Ajout de `lang="fr"`, `<meta name="viewport" content="width=device-width, initial-scale=1.0">`, `<meta name="description">` et d'un bloc `{% block head_preload %}`.
- **Template et livraison des médias (`app/templates/carousel/index.html.twig`) :**
  - Préchargement de l'image LCP (`<link rel="preload" as="image" imagesrcset="..." imagesizes="..." fetchpriority="high">`).
  - Utilisation de `srcset` (`480w`, `960w`) + `sizes="(max-width: 1024px) 92vw, 42vw"`, dimensions explicites `width`/`height` et attributs `alt` descriptifs sur toutes les images.
  - Chargement prioritaire uniquement pour la première image principale (`loading="eager"`, `fetchpriority="high"`, `decoding="sync"`), et `loading="lazy"` + `decoding="async"` pour toutes les autres guitares et les 100 miniatures.
  - Ajout de la classe `.carousel-section-deferred` (`content-visibility: auto; contain-intrinsic-size: auto 720px;` dans `app/assets/styles/app.css`) sur les sections hors écran.
  - Correction de l'imbrication invalide `<h2><p>...</p></h2>` via `striptags('<strong><em><a>')`, mise en page responsive (`flex-col lg:flex-row`), et encapsulation des miniatures dans des `<button type="button">` reliés à un script JS vanilla léger (12 lignes) pour afficher la photo cliquée dans le cadre principal.
- **SEO et Tailwind minifié (`app/public/robots.txt`, `app/var/tailwind/app.built.css`) :**
  - Création de `app/public/robots.txt` (`User-agent: *` / `Allow: /`) et recompilation via `tailwind:build --minify`, réduisant `app.built.css` de **13 015 o** à **7 933 o** (**-39,0 %**).

---

## 5. Conclusion

### 5.1 Nouvelles mesures (Après optimisation)

| Métrique | Avant (`dev`) | Après (`dev`, comparable) | Après (`prod`, VPS simulé) | Gain (Avant → Prod) |
| --- | --- | --- | --- | --- |
| **Requêtes SQL (à froid / à chaud)** | `164` / `164` | **`1`** (`19,23 ms`) / **`0`** | **`1`** / **`0`** (en cache) | **-99,4 %** (froid) / **-100 %** (chaud) |
| **Plan PostgreSQL (`EXPLAIN ANALYZE`)** | `Seq Scan` (`0,051 ms` ×164) | `0,481 ms` au total (1 JOIN) | `0,481 ms` au total (1 JOIN) | **164 allers-retours → 1** |
| **Poids total des 121 images** | `702,70 Mo` | **`1,45 Mo`** desktop / **`0,67 Mo`** mobile | **`1,45 Mo`** desktop / **`0,67 Mo`** mobile | **-99,79 %** / **-99,90 %** |
| **Poids initial transféré (Lighthouse)** | `26 001 KiB` (partiel) | **`205 KiB`** (31 req., 0 échec) | **`190 KiB`** (29 req., 0 échec) | **-99,27 %+** |
| **CSS (taille / temps de réponse)** | `13 015 o` / `3,77 s` | `7 933 o` / `4,85 s` (PHP dev) | `7 933 o` / **`14,2 ms`** (statique) | **-39,0 % taille** / **-99,6 % temps** |
| **HTML sur le fil (`gzip`)** | `66 482 o` (brut) | `18 585 o` (sur `164 448 o` avec toolbar) | **`11 172 o`** (sur `129 995 o`) | **-83,2 % sur le fil** |
| **Cache HTTP / validation `304`** | `no-cache, private` | `public, max-age=600, s-maxage=3600` + `304` (`0 o`) | `public, max-age=600, s-maxage=3600` + `304` (`0 o`) | Validation navigateur & CDN prête |
| **Pic mémoire PHP (Profiler)** | `6–10 MiB` | **`4,00 MiB`** | `N/A` (profiler désactivé) | **-33 % à -60 %** |
| **Lighthouse Mobile — Performance** | `55` | **`90`** | **`96`** | **+41 pts** |
| **Lighthouse Mobile — FCP / LCP** | `73,6 s` / `110,2 s` | `1,0 s` / `1,3 s` | **`0,8 s` / `1,3 s`** | **-98,9 %** FCP / **-98,8 %** LCP |
| **Lighthouse Mobile — Speed Index** | `99,9 s` | `21,3 s` | **`5,4 s`** | **-94,6 %** |
| **Lighthouse Desktop (Perf / FCP / LCP)** | `NO_FCP` (échec) | **`90`** (`0,3 s` / `0,4 s`) | **`96`** (`0,2 s` / `0,4 s`) | **Échec → 96 (LCP 0,4 s)** |
| **CLS (Mobile & Desktop)** | `0,016` | **`0,000`** | **`0,000`** | **-100 % de décalage visuel** |
| **Accessibilité / Bonnes pratiques / SEO** | `72` / `100` / `42` | `96` / `100` / `58` (`noindex`) | **`100` / `100` / `100`** | **100 / 100 / 100** |

> **Remarque sur le TTFB résiduel en local :** En environnement local `prod` (`php -S` sur volumes Docker montés sous Windows sans OPcache), Symfony met encore ~`2,96 s` à chaud (`3,4 s` dans Lighthouse) en raison du serveur mono-processus et des E/S inter-OS. Sur un VPS Linux natif doté de PHP-FPM + OPcache + Nginx/Apache, ce même code s'exécute en quelques millisecondes, ce qui permettra d'atteindre 99–100 en Performance.

### 5.2 Pistes d'amélioration futures (Infrastructure serveur et long terme)

Une fois l'accès à l'infrastructure serveur disponible, les actions suivantes permettront de franchir un palier supplémentaire :

1. **Déployer un CDN / Cache Edge (Cloudflare, Fastly ou CloudFront) :** `CarouselController` émet déjà `Cache-Control: max-age=600, public, s-maxage=3600, stale-while-revalidate=86400` et `ETag`. Un CDN disposant de points de présence en Europe servira le HTML et les WebP depuis Paris (~10–25 ms de RTT au lieu de ~120 ms transatlantique) tout en absorbant les pics de charge.
2. **Rapprocher le VPS des utilisateurs (France / UE) :** Héberger le serveur en Europe supprime ~100 ms de latence réseau pour chaque requête non cachée.
3. **Serveur web et runtime PHP de production :** Remplacer le serveur PHP intégré par **Nginx ou Caddy + PHP-FPM** (ou **FrankenPHP** en mode worker), activer **OPcache** avec préchargement (`app/config/preload.php`), activer **HTTP/2 et HTTP/3 (QUIC)**, activer la compression **Brotli** (15–20 % plus compacte que gzip) et configurer des en-têtes `Cache-Control: public, max-age=31536000, immutable` sur `/img/*` et `/assets/*` (ce qui résout immédiatement le dernier avertissement `cache-insight` de Lighthouse).
4. **Cache distribué et invalidation événementielle :** Basculer `cache.app` sur **Redis** ou **APCu** (avec tags Symfony) ou placer **Varnish** devant PHP, et déclencher une invalidation automatique via webhook Directus lors de la publication ou modification d'une guitare.
5. **Images nouvelle génération (AVIF + traitement à l'upload) :** Proposer **AVIF** avant WebP via `<picture><source type="image/avif">...</picture>` (-20 à -30 % supplémentaires) et automatiser le redimensionnement dès l'upload dans Directus afin qu'aucun JPEG de 18 Mo ne soit stocké en façade web.
6. **Pagination et budgets de performance CI :** Si le catalogue *Galaxie Boissières* dépasse 21 modèles, paginer ou charger progressivement les sections pour contenir la taille du DOM, et intégrer des seuils Lighthouse CI dans GitHub Actions pour prévenir toute régression.
