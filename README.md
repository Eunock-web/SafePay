# 🛡️ SafePay pour Laravel

Un package Laravel robuste pour intégrer facilement le système de paiement et de séquestre (Escrow) de **FedaPay** au sein de vos applications. C'est la solution idéale pour les plateformes, marketplaces et services nécessitant une rétention sécurisée des fonds avant validation et livraison.

---

## 📋 Prérequis

Avant d'installer le package, assurez-vous que votre environnement respecte les exigences minimales suivantes :

- **PHP** : 8.1 ou supérieur
- **Laravel** : 10.0 ou supérieur
- **Base de données** : Votre modèle `User` doit impérativement utiliser des **UUID** en tant que clé primaire (au lieu de l'auto-incrément classique).

---

## 🚀 Installation

Installez le package directement via Composer en utilisant la commande suivante :

```shell
composer require eunockweb/safepay
```

Une fois le package installé, publiez le fichier de configuration fourni par le package :

```shell
php artisan vendor:publish --tag=safepay-config
```

**(Optionnel)** Les migrations du package sont chargées automatiquement. Cependant, si vous souhaitez les visualiser ou les modifier directement dans votre dossier `database/migrations`, vous pouvez les publier avec cette commande :

```shell
php artisan vendor:publish --tag=safepay-migrations
```

Appliquez ensuite les migrations pour créer les tables nécessaires (`transactions` et `transaction_logs`) :

```shell
php artisan migrate
```
---

## ⚙️ Configuration

Pour que le package puisse communiquer avec l'API FedaPay, vous devez ajouter et configurer les variables suivantes dans votre fichier `.env` :

```env
# Clé secrète de votre compte FedaPay
FEDAPAY_SECRET_KEY="sk_sandbox_xxxxxxxxxxxxxxxxx"

# Environnement FedaPay ('sandbox' pour l'environnement de test, 'live' en production)
FEDAPAY_ENVIRONMENT="sandbox"

# Clé secrète de votre Webhook (trouvable dans votre dashboard FedaPay)
FEDAPAY_WEBHOOK_SECRET="whsec_xxxxxxxxxxxxxxxxx"
```

---

## 🛠️ Mise en place

Pour permettre à vos utilisateurs d'interagir nativement avec le système Escrow, ajoutez simplement le trait `HasPayments` à votre modèle `User` typique (`app/Models/User.php`) :

```php
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Safepay\Traits\HasPayments;

class User extends Authenticatable
{
    use HasPayments; // <-- Ajouter cette ligne

    // ... reste de votre modèle
}
```

---

## 💻 Utilisation

Le trait `HasPayments` ainsi que le package vous offrent des raccourcis intuitifs pour la gestion des fonds. Voici un aperçu des méthodes principales :

### 1. Créer le paiement FedaPay

Créez la transaction **côté serveur**, avec le client et le prestataire dans `custom_metadata`. SafePay s'appuie uniquement sur ces valeurs pour savoir à qui appartient le paiement : sans elles, il est refusé.

```php
$transaction = \FedaPay\Transaction::create([
    'description' => 'Commande #42',
    'amount' => $order->price,
    'currency' => ['iso' => 'XOF'],
    'callback_url' => route('orders.callback', $order),
    'custom_metadata' => [
        'client_id' => $order->client_id,
        'prestataire_id' => $order->prestataire_id,
    ],
]);
```

### 2. Bloquer des fonds (Charge Escrow)

Vérifie le paiement auprès de FedaPay, bloque les fonds et valide votre commande.

```php
// Le prestataire et le montant viennent de VOTRE commande, jamais de la requête.
$result = $request->user()->chargeEscrow($transactionId, $order->prestataire_id, $order->price);

if ($result['success']) {
    $order->markAsPaid($result['transaction']); // Safepay\Models\Transaction
}
```

L'appel échoue si le paiement appartient à un autre client, vise un autre prestataire ou n'a pas exactement le montant attendu. Il ne réussit **qu'une seule fois** par paiement : ensuite, `$result['already_charged']` vaut `true`. Un même paiement ne peut donc pas valider deux commandes.

### 3. Libérer les fonds (Release Escrow)

Une fois la commande livrée ou le service validé, le client libère les fonds pour que le prestataire les reçoive :

```php
use Illuminate\Http\Request;

public function validerCommande(Request $request, string $transactionId)
{
    // Seul le client qui a payé peut libérer les fonds.
    $result = $request->user()->releaseEscrow($transactionId);

    if ($result['success']) {
        return response()->json(['message' => 'Le versement au prestataire est lancé.', 'status' => $result['status']]);
    }

    return response()->json(['error' => $result['message']], 400);
}
```

> ⚠️ `EscrowService::release()` ne vérifie **pas** qui fait la demande. Réservez-le à un traitement interne ou à un administrateur dont vous avez contrôlé les droits.

- **Statut** : `released` signifie que FedaPay a confirmé l'envoi. Tant que le versement est en cours, le statut reste `releasing`. S'il échoue, les fonds repassent en `escrow_lock` et vous pouvez relancer la libération.
- **Confirmation des versements** : la commande `safepay:sync-payouts` est planifiée automatiquement toutes les 5 minutes. Le [planificateur Laravel](https://laravel.com/docs/scheduling#running-the-scheduler) (`php artisan schedule:run` en cron) doit donc être actif.
- **Remboursement** : le paiement est revérifié auprès de FedaPay juste avant le versement. S'il a été remboursé, même partiellement, rien n'est versé et les fonds restent bloqués.
- **Transaction SQL** : n'appelez jamais la libération dans un `DB::transaction()`, elle serait refusée. Un rollback effacerait la trace d'un versement déjà parti.

> **Commission et délai** : `ESCROW_COMMISSION` (en %, défaut 2.5) est retenue sur le versement au prestataire (montant versé = montant − commission, enregistrée dans `transactions.commission`). `ESCROW_DELAY` (en heures, défaut 48, `0` pour désactiver) planifie une libération automatique via `ReleaseEscrowJob`. Cela nécessite un driver de queue autre que `sync` et un worker actif ; avec `sync`, aucune libération automatique n'est planifiée.

### 4. Consulter l'historique (Escrow Transactions)

Récupérer facilement l'historique des transactions liées à la plateforme par l'utilisateur connecté en passant par la relation Eloquent :

```php
$user = auth()->user();

// Liste des transactions
$transactions = $user->escrowTransactions()->latest()->get();
```

---

## 🪝 Webhook

Pour que la plateforme soit synchronisée avec l'état réel du paiement FedaPay de l'utilisateur, vous devez mettre en place un Webhook. Le package expose déjà une route prête à l'emploi.

L'endpoint à configurer est :
`POST https://votre-domaine.com/webhook/fedapay`

**Comment le configurer :**

1. Connectez-vous à votre [Dashboard FedaPay](https://live.fedapay.com/).
2. Allez dans **Webhooks > Créer un Webhook**.
3. Renseignez l'URL de destination : `https://votre-domaine.com/webhook/fedapay`.
4. Sélectionnez les événements pertinents (ex: `transaction.approved`, `transaction.canceled`).
5. Copiez la clé **Signature (Secret Key)** générée par FedaPay.
6. Collez-la dans votre `.env` à la variable `FEDAPAY_WEBHOOK_SECRET`.

**Important** :
- La route est enregistrée dans le groupe `api` (pas de CSRF). Si `FEDAPAY_WEBHOOK_SECRET` est absent, le webhook répond `500` et rien n'est traité.
- Le client et le prestataire ne sont **jamais** lus depuis la requête du webhook : renseignez-les à la création de la transaction FedaPay via `custom_metadata` (`client_id` et `prestataire_id`).
- Le traitement passe par la queue (5 essais avec backoff) : lancez un worker (`php artisan queue:work`).

---

## ⬆️ Mise à niveau depuis la v1.2

Ces changements corrigent des failles de sécurité et modifient l'utilisation du package :

1. Lancez `php artisan migrate`.
2. Ajoutez `client_id` et `prestataire_id` dans les `custom_metadata` de vos transactions FedaPay.
3. Passez le montant attendu en 3ᵉ argument de `chargeEscrow()`.
4. Activez le planificateur Laravel.
5. Un utilisateur lié à des transactions ne peut plus être supprimé de la base : anonymisez-le ou utilisez les `SoftDeletes`.

Les paiements déjà enregistrés sont considérés comme utilisés : `chargeEscrow()` les refusera. Leur libération fonctionne normalement.

Avec **SQLite sous Laravel 10**, une base existante conserve la suppression en cascade, car ce driver ne sait pas modifier une clé étrangère.

---

## 🧪 Tests

Si vous souhaitez contribuer ou simplement vérifier que le package fonctionne parfaitement avant déploiement, exécutez la commande PHPUnit intégrée :

```shell
./vendor/bin/phpunit
```

Tous les tests unitaires et fonctionnels du package seront lancés pour vérifier que le comportement du séquestre et la vérification des signatures du Webhook sont intègres.

---

## 🤝 Comment contribuer ?

Vous avez identifié un problème ou souhaitez apporter une amélioration ? Suivez ces quelques étapes :

1. **Fork** du dépôt.
2. Créez une nouvelle branche de fonctionnalité (`git checkout -b feature/AjoutSuperFonctionnalite`).
3. **Commit** de vos modifications (`git commit -m 'Ajout de la super fonctionnalité'`).
4. **Push** sur votre la branche (`git push origin feature/AjoutSuperFonctionnalite`).
5. Ouvez une **Pull Request**.

Si vous rencontrez des bugs ou que vous avez des idées de nouvelles fonctionnalités, n'hésitez pas à ouvrir une Issue !
