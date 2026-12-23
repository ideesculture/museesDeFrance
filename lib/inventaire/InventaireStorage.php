<?php
/**
 * Stockage des registres (biens affectés, biens déposés) : connexion à la base et installation
 * automatique des tables manquantes.
 *
 * La connexion utilise les réglages db_* de museesDeFrance.conf. Si db_user y est vide, les registres
 * sont rangés dans la base de CollectiveAccess (tables préfixées inventaire_, sans collision avec ca_*).
 * Les tables absentes sont créées au premier accès, à partir de assets/inventaire_db_structure/db_structure.sql.
 */
require_once(__CA_LIB_DIR__."/Db.php");
require_once(__CA_LIB_DIR__."/Configuration.php");

class InventaireStorageException extends Exception {}

class InventaireStorage {
    /** Tables attendues, dans l'ordre de création */
    const TABLES = array("inventaire_inventaire", "inventaire_inventaire_photo", "inventaire_depot", "inventaire_depot_photo");

    /** @var Db|null connexion partagée pour la requête en cours */
    private static $db = null;
    /** @var string|null message de la dernière erreur, pour ne pas retenter à chaque objet */
    private static $error = null;
    /** @var array tables créées pendant cette requête */
    private static $created = array();

    /**
     * Configuration du plugin : conf/local/museesDeFrance.conf si présent, sinon conf/museesDeFrance.conf
     * @return Configuration
     */
    public static function config() {
        $vs_plugin_path = __CA_BASE_DIR__."/app/plugins/museesDeFrance";
        if (file_exists($vs_plugin_path.'/conf/local/museesDeFrance.conf')) {
            return Configuration::load($vs_plugin_path.'/conf/local/museesDeFrance.conf');
        }
        return Configuration::load($vs_plugin_path.'/conf/museesDeFrance.conf');
    }

    /**
     * Connexion aux registres, tables installées.
     * @param Configuration|null $po_config configuration du plugin
     * @return Db
     * @throws InventaireStorageException si la base est injoignable ou si une table ne peut pas être créée
     */
    public static function db($po_config = null) {
        if (self::$db) { return self::$db; }
        if (self::$error !== null) { throw new InventaireStorageException(self::$error); }
        if (!$po_config) { $po_config = self::config(); }

        $vs_target = "base de CollectiveAccess";
        try {
            if (trim((string)$po_config->get("db_user")) === "") {
                // aucun compte donné pour les registres : base de CollectiveAccess
                $o_db = new Db();
            } else {
                // le pilote est celui de CollectiveAccess ("mysql" n'existe plus depuis la version 2.0)
                $vs_target = "base « ".$po_config->get("db_database")." » sur ".$po_config->get("db_host").", compte « ".$po_config->get("db_user")." »";
                $vs_type = (string)Configuration::load()->get("db_type");
                $o_db = new Db("", array(
                    "username" => $po_config->get("db_user"),
                    "password" => $po_config->get("db_password"),
                    "host" => $po_config->get("db_host"),
                    "database" => $po_config->get("db_database"),
                    "type" => ($vs_type !== "") ? $vs_type : "mysqli"
                ));
            }
            if (!$o_db->connected()) {
                throw new InventaireStorageException("connexion refusée");
            }
            self::$created = self::installMissingTables($o_db);
        } catch (Throwable $e) {
            self::$error = ($e instanceof InventaireStorageException && $e->getPrevious() === null && strpos($e->getMessage(), "table") !== false)
                ? $e->getMessage()
                : "connexion impossible (".$vs_target.") : ".$e->getMessage();
            throw new InventaireStorageException(self::$error, 0, $e);
        }
        return self::$db = $o_db;
    }

    /**
     * Tables créées par db() pendant cette requête (vide si elles existaient déjà)
     * @return array
     */
    public static function createdTables() {
        return self::$created;
    }

    /**
     * Instructions CREATE TABLE lues dans db_structure.sql, par nom de table
     * @return array
     * @throws InventaireStorageException si le fichier est illisible ou incomplet
     */
    public static function createStatements() {
        $vs_file = __CA_BASE_DIR__."/app/plugins/museesDeFrance/assets/inventaire_db_structure/db_structure.sql";
        $vs_sql = @file_get_contents($vs_file);
        if (!is_string($vs_sql) || !preg_match_all('/CREATE TABLE `(inventaire_[a-z_]+)` \(.*?\)[^;()]*;/s', $vs_sql, $va_matches, PREG_SET_ORDER)) {
            throw new InventaireStorageException("structure des tables illisible : ".$vs_file);
        }
        $va_statements = array();
        foreach ($va_matches as $va_match) {
            $va_statements[$va_match[1]] = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', rtrim($va_match[0], ';'));
        }
        if ($va_absent = array_diff(self::TABLES, array_keys($va_statements))) {
            throw new InventaireStorageException("structure des tables incomplète : ".join(", ", $va_absent));
        }
        return $va_statements;
    }

    /**
     * Crée les tables absentes ; ne touche jamais à une table existante.
     * @param Db $po_db
     * @return array noms des tables créées
     * @throws InventaireStorageException
     */
    public static function installMissingTables($po_db) {
        $va_existing = array();
        $qr_res = $po_db->query("SHOW TABLES LIKE 'inventaire\\_%'");
        if ($qr_res) {
            while ($qr_res->nextRow()) {
                $va_row = $qr_res->getRow();
                $va_existing[] = strtolower((string)reset($va_row));
            }
        }
        $va_missing = array_values(array_diff(self::TABLES, $va_existing));
        if (!$va_missing) { return array(); }

        $va_statements = self::createStatements();
        foreach ($va_missing as $vs_table) {
            $po_db->query($va_statements[$vs_table]);
            if ($po_db->numErrors()) {
                throw new InventaireStorageException("création de la table ".$vs_table." impossible : ".join(" ; ", $po_db->getErrors()));
            }
        }
        return $va_missing;
    }
}
