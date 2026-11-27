<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/database.php';

requireRole(['GERANT', 'ADMINISTRATEUR']);

if (!isPost()) {
    redirect('gerant/stock.php');
}

verifyCsrfToken();

try {
    $productId = postPositiveInt('id_produit');
    $quantity = postDecimal('quantite', 0.001, 999_999.999, 3);
    $type = postEnum('type_mouvement', ['ENTREE', 'AJUSTEMENT_POSITIF', 'AJUSTEMENT_NEGATIF']);
    $motif = postString('motif', 255);
    $reference = postString('reference_source', 120);

    if ($motif === '') {
        throw new RuntimeException('Les informations du mouvement sont invalides.');
    }

    $pdo = db();
    $pdo->beginTransaction();
    $stockStatement = $pdo->prepare(
        'SELECT quantite_stock FROM produits WHERE id_produit = :produit FOR UPDATE'
    );
    $stockStatement->execute(['produit' => $productId]);
    $stockValue = $stockStatement->fetchColumn();
    if ($stockValue === false) {
        throw new RuntimeException('Produit introuvable.');
    }

    $stockBefore = (float) $stockValue;
    $isAddition = in_array($type, ['ENTREE', 'AJUSTEMENT_POSITIF'], true);
    $stockAfter = round($stockBefore + ($isAddition ? $quantity : -$quantity), 3);
    if ($stockAfter < 0) {
        throw new RuntimeException('Le stock disponible est insuffisant pour cette sortie.');
    }

    $statement = $pdo->prepare(
        'INSERT INTO mouvements_stock (
          id_produit, id_ligne_commande, id_utilisateur, type_mouvement, quantite,
          stock_avant, stock_apres, motif, reference_source
        ) VALUES (:produit, NULL, :utilisateur, :type, :quantite, :stock_avant, :stock_apres, :motif, :reference)'
    );
    $statement->execute([
        'produit' => $productId,
        'utilisateur' => currentUser()['id'],
        'type' => $type,
        'quantite' => $quantity,
        'stock_avant' => $stockBefore,
        'stock_apres' => $stockAfter,
        'motif' => $motif,
        'reference' => $reference !== '' ? $reference : null,
    ]);

    // La mise à jour explicite garde le stock correct même si la base n'a pas les déclencheurs SQL.
    $pdo->prepare('UPDATE produits SET quantite_stock = :stock WHERE id_produit = :produit')
        ->execute(['stock' => $stockAfter, 'produit' => $productId]);

    $movementId = (int) $pdo->lastInsertId();
    $auditStatement = $pdo->prepare('SELECT * FROM mouvements_stock WHERE id_mouvement_stock = :id');
    $auditStatement->execute(['id' => $movementId]);
    recordAuditEvent($pdo, 'MOUVEMENT_STOCK', 'STOCK', $movementId, null, $auditStatement->fetch() ?: null);
    $pdo->commit();

    flash('success', 'Le mouvement de stock a été enregistré.');
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', $exception->getMessage());
}

redirect('gerant/stock.php');
