<?php
    $vs_error = (string)$this->getVar('storage_error');
    $vb_admin = (bool)$this->getVar('is_administrator');
?>
<h1>Registres réglementaires indisponibles</h1>
<p>Les registres des biens affectés et des biens déposés ne peuvent pas être ouverts : leur base de données n'est pas utilisable.</p>
<?php if ($vb_admin) { ?>
<p><b>Cause :</b> <?php print htmlspecialchars($vs_error, ENT_QUOTES, 'UTF-8'); ?></p>
<p>Vérifiez les réglages <code>db_host</code>, <code>db_database</code>, <code>db_user</code> et <code>db_password</code> de
<code>app/plugins/museesDeFrance/conf/local/museesDeFrance.conf</code>. Si <code>db_user</code> est laissé vide, les registres sont
rangés dans la base de CollectiveAccess. Les tables sont créées automatiquement dès que la connexion fonctionne.</p>
<?php } else { ?>
<p>Signalez ce message à l'administrateur de la base.</p>
<?php } ?>
