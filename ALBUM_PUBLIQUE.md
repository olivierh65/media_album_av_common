# Album public — visibilité publique d’un média dans un album

Ce document décrit le fonctionnement de l’option **`visu_public`** portée par les liens album → média (`field_media_album_av_media`). Elle permet d’exposer certains médias d’un album aux visiteurs anonymes **sans rendre l’album lui-même public** et sans modifier les règles Drupal des autres médias.

## 1. Deux niveaux de visibilité à ne pas confondre

1. **Accès au nœud album** : publication et droits Drupal habituels sur le nœud (`node` / nodeaccess). Un album publié doit rester accessible à l’utilisateur pour que ses médias soient visibles en front.
2. **Visibilité du média dans l’album** : restriction propre à chaque lien album → média (`allowed_roles`, `allowed_users`, `in_album_gallery`, `visu_public`).

`visu_public = TRUE` agit uniquement au **niveau du lien**. Il ne publie pas le nœud album, ne change pas ses droits et ne rend pas le média public ailleurs que dans le contexte de cet album.

Les albums non publiés sont des conteneurs : dans la génération des galeries, l’accès au nœud n’est pas exigé pour un album non publié, afin que des médias publiés puissent apparaître même si les membres ne peuvent pas ouvrir directement la page de l’album.

## 2. Modèle de données

Le champ `field_media_album_av_media`, de type personnalisé `media_album_media_reference` (classe `MediaAlbumMediaReference`), vit dans le module `media_album_av`.

Colonnes par élément de lien :

| Colonne | Rôle |
|---|---|
| `target_id` | MID du média lié. |
| `allowed_roles` | Rôles autorisés sur ce lien (sérialisés par le champ). |
| `allowed_users` | UID autorisés sur ce lien (sérialisés par le champ). |
| `in_album_gallery` | `1` par défaut : le média entre dans la galerie. `0` : masqué de la galerie front, même si `visu_public = TRUE`. |
| `visu_public` | `NULL` par défaut : comportement historique. `1` : média publiquement visible dans cet album. |

`visu_public` est **nullable** afin de préserver exactement le comportement existant pour tous les liens déjà en base. Un lien public est stocké avec `1` ; un lien non public revient à `NULL`.

L’option est transportée par :

- le widget de référence des médias dans l’album ;
- l’action de configuration d’accès (`SetAlbumAccessAction`) et son formulaire (`ActionConfigForm`) ;
- l’export/import d’albums (`MediaAlbumAvExportImport`) ;
- la light table d’édition (`MediaAlbumLightTableStyle`, JavaScript associé, badge et template Twig) ;
- les configurations Views des galeries `media_album_fancybox` et `media_album_glightbox`.

## 3. Règle centrale d’accès

La source de vérité pour les **listes et galeries frontend** est :

`Drupal\media_album_av_common\Service\AlbumMediaAccessService::canViewMediaInAlbum()`

Méthodes principales :

- `canViewMediaInAlbum($media, $album, $account, $respect_gallery_flag = TRUE)`
- `filterMediasForAlbum($medias, $album, $account, $respect_gallery_flag = TRUE)`
- `matchesLinkRestrictions($roles, $users, $in_gallery, $account, $respect_gallery_flag, $visu_public, $public_only)`

Ordre d’évaluation :

1. **Permission de contournement** `bypass albumav secure access` : autorise immédiatement.
2. **Accès au nœud album** si l’album est publié : refuse si l’utilisateur ne peut pas voir l’album.
3. **Restrictions du lien album → média** :
   - `visu_public = TRUE` : autorise le média sans tenir compte de `allowed_roles`, `allowed_users` ni de `media->access('view')`. L’accès au nœud album reste requis et `in_album_gallery = 0` continue de masquer le média en galerie.
   - `visu_public = NULL` : application habituelle des rôles, utilisateurs et du drapeau de galerie, puis règle de secours ci-dessous.
4. **Accès Drupal au média** : autorisé si `media->access('view')` est vrai **ou** si l’album est visible par l’utilisateur (règle de secours identique à celle utilisée pour la livraison des fichiers).

Les clés du tableau de médias sont conservées par `filterMediasForAlbum()` afin de ne pas casser les tableaux de préchargement indexés par MID.

## 4. Sélection publique automatique pour les anonymes

Lorsque l’album possède **au moins un lien** avec `visu_public = TRUE`, les comptes anonymes passent en mode **sélection publique** :

- seuls les médias liés avec `visu_public = TRUE` sont visibles dans cet album ;
- les autres médias liés au même album sont masqués aux anonymes, même si leurs rôles/utilisateurs sont vides, même s’ils sont publiés et même si l’utilisateur peut voir l’album ;
- un média non lié à cet album n’est pas exposé par cette sélection ;
- si un lien public a aussi `in_album_gallery = 0`, il reste masqué de la galerie ;
- un compte authentifié conserve les règles normales par lien ;
- si l’album ne contient aucun lien public, le comportement anonyme historique reste inchangé.

Cette règle évite qu’un album rendu visible aux anonymes expose tous ses autres médias via la règle de secours « album visible ⇒ média visible ».

## 5. Résumé pratique

| Situation | Anonyme | Authentifié |
|---|---|---|
| Album publié non visible par l’utilisateur | Aucun média via cet album | Aucun média via cet album |
| Album non publié (conteneur) | Règles du lien et accès média | Règles du lien et accès média |
| Lien `visu_public = 1`, `in_album_gallery = 1` | Visible | Visible |
| Lien `visu_public = 1`, `in_album_gallery = 0` | Masqué de la galerie | Masqué de la galerie |
| Lien `visu_public = NULL` dans un album possédant au moins un lien public | Masqué | Règles normales rôle/utilisateur + accès média |
| Lien `visu_public = NULL` dans un album sans lien public | Règles normales | Règles normales |
| Utilisateur avec `bypass albumav secure access` | Tout est autorisé | Tout est autorisé |

La livraison directe des fichiers reste protégée par le contrôle d’accès de `media_album_s3` (`AlbumMediaAccess`), qui constitue le filet de sécurité pour les requêtes de fichiers hors galerie.

## 6. Éditeur / light table

La light table d’édition n’utilise **pas** `AlbumMediaAccessService` pour sa liste principale : les éditeurs doivent continuer à voir les médias masqués ou restreints, avec leurs badges. `respect_gallery_flag = FALSE` est utilisé pour les afficher y compris lorsque `in_album_gallery = 0`.

Le statut public est signalé dans l’interface d’édition par le badge prévu à cet effet. Les éditeurs ne doivent donc pas servir de référence pour juger de la visibilité frontend : celle-ci est déterminée par `AlbumMediaAccessService`.

## 7. Vues, relations et intégrité des données

Les relations Views `field_media_album_av_media` sont **requises** (`required: true`) dans :

- `views.view.media_album_av_editor`
- `views.view.media_album_av` (Fancybox)
- `views.view.media_album_glightbox` (GLightbox)

Une relation requise produit un `INNER JOIN` et écarte les lignes dont le média n’existe plus. En complément, `media_album_av_common_views_query_alter()` ajoute pour ces trois vues la condition :

```sql
alias.mid IN (SELECT mid FROM media)
```

Cette double protection évite le crash Views `getCacheTags() on NULL` lorsqu’une référence album → média est orpheline ou qu’une ligne `media_field_data` existe sans ligne de base dans `media`. Le champ `visu_public` est sélectionné dans les vues de galerie publiques.

## 8. Mises à jour et compatibilité

- `media_album_av_update_10323()` : ajoute la colonne `visu_public` au champ de lien. Les liens existants restent à `NULL`.
- `media_album_av_update_10324()` : supprime les références album → média orphelines.
- `media_album_av_update_10325()` : repasse le nettoyage en se basant sur la table de base `media` (et non seulement `media_field_data`).
- `media_album_av_common_update_10006()` : rend la relation requise dans la vue éditeur.
- `media_album_fancybox_update_10007()` et `media_album_glightbox_update_10004()` : même correction pour les vues de galerie.
- `media_album_av_common_views_query_alter()` : garde défensive sur les trois vues.

Lors d’une nouvelle modification du champ, conserver la sémantique `TRUE = 1`, non public = `NULL`, et ne jamais transformer les valeurs existantes en `0` par défaut sans vérifier l’impact sur les règles historiques.

## 9. Tests et validation

Tests unitaires : `media_album_av_common/tests/src/Unit/Service/AlbumMediaAccessServiceTest.php`.

Ils couvrent notamment la matrice :

- `visu_public` et contournement des rôles/utilisateurs ;
- maintien de l’accès au nœud album ;
- `in_album_gallery = 0` ;
- sélection publique anonyme (`public_only`) ;
- absence de lien public et comportement historique ;
- règle de secours « album visible » pour les membres ;
- permission de bypass.

Commande de test utilisée dans le projet :

```bash
vendor/bin/phpunit -c web/core/phpunit.xml.dist web/modules/custom/media_album_av_common/tests/src/Unit/Service/AlbumMediaAccessServiceTest.php
```

## 10. Fichiers de référence

- `media_album_av_common/src/Service/AlbumMediaAccessService.php`
- `media_album_av_common/src/Plugin/Action/SetAlbumAccessAction.php`
- `media_album_av_common/src/Form/ActionConfigForm.php`
- `media_album_av_common/media_album_av_common.module` (`media_album_av_common_views_query_alter`)
- `media_album_av_common/media_album_av_common.install`
- `media_album_av/src/Plugin/Field/FieldType/MediaAlbumMediaReference.php`
- `media_album_av/src/Plugin/Field/FieldWidget/MediaAlbumMediaBrowserWidget.php`
- `media_album_av/src/Plugin/Field/FieldWidget/MediaAlbumMediaReferenceWidget.php`
- `media_album_av/src/Service/MediaAlbumAvExportImport.php`
- `media_album_av/media_album_av.install`
- `media_album_light_table_style/src/Plugin/views/style/MediaAlbumLightTableStyle.php`
- `media_album_light_table_style/js/media-light-table-roles.js`
- `media_album_fancybox/src/Plugin/views/style/AlbumFancyboxGallery.php`
- `media_album_glightbox/src/Plugin/views/style/AlbumGlightboxGallery.php`
