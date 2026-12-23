<?php
require_once(__CA_APP_DIR__."/plugins/museesDeFrance/lib/inventaire/InventaireStorage.php");

/**
 * Pour les contrôleurs des registres : vérifie au début d'une action que le stockage est utilisable
 * (tables créées au besoin), et affiche sinon un message au lieu d'une erreur fatale.
 */
trait InventaireStorageGuard {
    /**
     * @return bool false si le stockage est inutilisable ; l'écran d'explication est alors déjà rendu
     */
    protected function storageReady() {
        try {
            InventaireStorage::db();
        } catch (InventaireStorageException $e) {
            $this->view->setVar('storage_error', $e->getMessage());
            $this->view->setVar('is_administrator', (bool)$this->request->user->canDoAction('is_administrator'));
            $this->render('inventaire_storage_error_html.php');
            return false;
        }
        if ($va_created = InventaireStorage::createdTables()) {
            $this->notification->addNotification("Registres réglementaires : tables installées (".join(", ", $va_created).").", __NOTIFICATION_TYPE_INFO__);
        }
        return true;
    }
}
