# Test instable (flaky) — `ChatbotStreamTest`

> Rapport pour la prochaine session de corrections. Rédigé à partir d'une
> exécution réelle du gate E2E pendant le fix « toggle de commentaire mort »
> (déc. 2026).

## Résumé

Le test Browser suivant échoue de façon non déterministe sous charge parallèle :

- **Fichier** : `tests/Browser/ChatbotStreamTest.php`
- **Test** : `it('opens a new conversation from the landing page with its pending reply rendered')` (ligne 398)
- **Assertion qui casse** : ligne 419

```php
expect($threadId)->not->toBe('')
    ->and($page->script('location.pathname'))->toBe('/chatbot/'.$threadId);
```

## Signature de l'échec

```
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'/chatbot/01m95q55d7dfjfwjc2vdtptdfb'   // /chatbot/<threadId> attendu
+'/chatbot'                               // landing page : la navigation n'a pas abouti
```

L'URL est encore `/chatbot` (la page d'accueil) au moment de l'assertion : le
`router.visit()` Inertia vers la nouvelle conversation n'a pas terminé sa
navigation client-side.

## Preuves (observations, pas suppositions)

| Contexte | Tests | Résultat |
|---|---|---|
| Gate E2E **avec** mes 3 nouveaux tests (`AuditActivityTest` 9 → 12) — run 1 | 252 | ❌ 1 échec (ce test) |
| Gate E2E **avec** mes 3 nouveaux tests — run 2 | 252 | ❌ 1 échec (même test, même signature) |
| Arbre **propre** (`git stash`, sans mon fix) | 249 | ✅ 249/249 |
| Ce fichier seul, hors parallèle (`php artisan test tests/Browser/ChatbotStreamTest.php`) | 5 | ✅ 5/5 |
| Gate E2E **avec** mes 3 nouveaux tests — run 3 (code identique aux runs 1-2) | 252 | ✅ 252/252 |

Lecture décisive : les runs 1, 2 et 3 partagent un **code identique** — deux
échouent, le troisième passe. Le test n'est donc pas cassé de façon
déterministe par le diff ; il flake selon la charge/timing parallèle. Mon diff
(`activity-event-row.tsx` + 3 tests dans `AuditActivityTest.php`) ne touche pas
la page Chatbot — la page `/chatbot` n'importe ni `ActivitySection` ni
`ActivityEventRow` (vérifié par grep sur le graphe d'imports). La cause racine
est donc dans le test lui-même (une course non attendue), pas dans le fix.

## Cause racine

Deux pipelines asynchrones indépendants se déclenchent sur le même HTTP 202 :

1. **L'enregistrement du fake** (`installChatEventSourceFake`, lignes 85-93) :

   ```js
   if (method === 'POST' && url.includes('/chat/threads')) {
       return originalFetch(input, init).then((response) => {
           response.clone().json().then((body) => {
               window.__chatFake.turnResponses.push(body);   // ← signal d'attente
           }).catch(() => {});
           return response;
       });
   }
   ```

2. **La navigation Inertia** de l'app (`resources/js/Pages/Chatbot/Index.tsx`,
   lignes 62-66) :

   ```js
   .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
   .then((turn: { threadId: string }) => {
       router.visit(route('chatbot.show', turn.threadId));   // ← async, jamais attendu
   })
   ```

Le test attend uniquement le **pipeline 1** :

```php
waitForChatPredicate($page, 'window.__chatFake.turnResponses.length > 0', 'the 202 response was recorded');
$threadId = $page->script('window.__chatFake.turnResponses[0].threadId');
// ↓ assert IMMÉDIATEMENT sur location.pathname, sans attendre le pipeline 2
expect(...)->and($page->script('location.pathname'))->toBe('/chatbot/'.$threadId);
```

`location.pathname` ne change qu'une fois que le `router.visit()` Inertia a
récupéré les props de la nouvelle page et swappé l'URL/DOM. Sous
`--parallel --processes=8` (8 processus qui chacun pilotent un navigateur), la
navigation peut trainer derrière l'enregistrement du fake : l'assertion court
sur la navigation et lit `/chatbot`. C'est une **course non attendue** — le test
n'attend jamais l'état asynchrone qu'il asserte.

Pourquoi ça apparait maintenant : ajouter 3 tests à `AuditActivityTest.php`
change la répartition/charge de ParaTest entre les 8 workers, ce qui a suffit à
exposer la course. Le test pouvait flaker à n'importe quel moment ; ce n'est
pas mon fix qui l'a cassé, c'est lui qui a révélé un test mal synchronisé.

## Correctif recommandé (prochaine session)

Attendre la navigation elle-même avant d'asserter l'URL. Insertion minimale entre
la lecture de `$threadId` et l'assertion (ligne 419) :

```php
waitForChatPredicate($page, 'window.__chatFake.turnResponses.length > 0', 'the 202 response was recorded');

// Le visit Inertia vers le nouveau fil est asynchrone : attendre que l'URL
// se pose avant de l'asserter, sinon l'assertion court sur la navigation.
waitForChatPredicate($page, "location.pathname.startsWith('/chatbot/')", 'the new conversation opened');

$threadId = $page->script('window.__chatFake.turnResponses[0].threadId');
expect($threadId)->not->toBe('')
    ->and($page->script('location.pathname'))->toBe('/chatbot/'.$threadId);
```

`startsWith('/chatbot/')` (avec le slash final) ne satisfait que l'URL du fil
(`/chatbot/<id>`), jamais la landing (`/chatbot`) — la condition d'attente est
donc exacte.

**Variante plus stricte** (attend directement l'URL cible, remplace alors
l'assertion redondante) :

```php
waitForChatPredicate(
    $page,
    "location.pathname === '/chatbot/' + window.__chatFake.turnResponses[0].threadId",
    'the new conversation opened',
);
```

### Vérification après correctif

```bash
php artisan test tests/Browser/ChatbotStreamTest.php   # hors parallèle : doit rester vert
composer test:e2e                                       # gate complet : doit être vert
```

Idéalement faire tourner le gate complet 2-3 fois pour valider que la course
est bien neutralisée sous charge (le flake ne se manifeste pas à chaque run).

## Portée

- Seul ce test asserte `location.pathname` après un `turnResponses` (grep : les
  lignes 320 et 376 attendent le même signal mais n'asserteront jamais l'URL).
  Le correctif est donc localisé à ce test ; les autres instances du motif
  `waitForChatPredicate(... turnResponses ...)` méritent un coup d'œil lors de
  la session, même si elles ne cassent pas aujourd'hui.