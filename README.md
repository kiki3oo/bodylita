# BodyLita, page de test (10 flacons)

Service isolé pour `bodylita.online` : page + `order.php`, sans base de données. À déployer dans son propre projet Easypanel, sans toucher à SANADOKOM.

- Port : 80. Volume **obligatoire** : `/data` (commandes, stock). Sans volume, un redéploiement efface les commandes.
- Une seule instance.

| Variable | Rôle |
|---|---|
| `SANADOKOM_URL` | `https://<domaine SANADOKOM>/api/webhooks/orders` |
| `SANADOKOM_SECRET` | webhookSecret du store « BodyLita Maroc » (à saisir dans Easypanel seulement) |
| `SANADOKOM_SIMULATION` | `1` pendant le test de bout en bout, puis vide |
| `ORDERS_OPEN` | `1` pour accepter les commandes ; sinon le formulaire est fermé (le mode `?qa=1` marche toujours) |
| `INITIAL_STOCK` | `10` par défaut, lu au premier démarrage seulement |
| `TRUST_CLOUDFLARE` | `1` seulement si le domaine passe par Cloudflare |
| `WHATSAPP`, `CALL_FROM` | numéros affichés |
| `SELLER_NAME`, `SELLER_ADDRESS`, `SELLER_PHONE`, `SELLER_ICE`, `SELLER_EMAIL` | bloc vendeur, masqué tant que le nom est vide |

Sans URL ou secret SANADOKOM, les commandes sont gardées et réessayées pendant 20 h, puis marquées en échec : configurer SANADOKOM **avant** les publicités.

- Test sans effet : `https://bodylita.online/?qa=1`
- État des envois : `php order.php --status` dans la console du service
- Modifier le stock : écrire `{"units": N}` dans `/data/stock.json`

Microsoft Clarity : `clarityId` dans `site/index.html` (vide = désactivé, aussi désactivé avec `?qa=1`). Le bloc de commande est masqué et l'enregistrement s'arrête avant la page de remerciement. Événements : `form_start`, `whatsapp_click`, `order_ok`.
