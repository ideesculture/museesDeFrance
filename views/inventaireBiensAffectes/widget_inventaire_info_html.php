<?php
/* ----------------------------------------------------------------------
 * app/views/manage/widget_set_info_html.php :
 * ----------------------------------------------------------------------
 * CollectiveAccess
 * Open-source places management software
 * ----------------------------------------------------------------------
 *
 * Software by Whirl-i-Gig (http://www.whirl-i-gig.com)
 * Copyright 2010 Whirl-i-Gig
 *
 * For more information visit http://www.CollectiveAccess.org
 *
 * This program is free software; you may redistribute it and/or modify it under
 * the terms of the provided license as published by Whirl-i-Gig
 *
 * CollectiveAccess is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTIES whatsoever, including any implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 * This source code is free and modifiable under the terms of
 * GNU General Public License. (http://www.gnu.org/copyleft/gpl.html). See
 * the "license.txt" file for details, or visit the CollectiveAccess web site at
 * http://www.CollectiveAccess.org
 *
 * ----------------------------------------------------------------------
 */

    $vs_plugin_url = $this->getVar("plugin_url");
?>
<div>
	<img src="<?php print $vs_plugin_url; ?>/views/images/inventaire_256x256.png" style="width: 84%;height:auto;padding-left:8%;"/>
</div>

<h3>Documentation :
	<div>Service des musées de France :<br/>
		<a class='button' href="https://www.culture.gouv.fr/thematiques/musees/pour-les-professionnels/conserver-et-gerer-les-collections/informatiser-les-collections-d-un-musee-de-france/informatisation-reglementaire-des-collections-d-un-musee-de-france/mettre-en-aeuvre-l-edition-informatisee-reglementaire-des-registres-d-inventaire-et-de-depot-d-un-musee-de-france" target="_blank" rel="noopener">Édition informatisée des registres</a><br/>
		<a class='button' href="https://www.culture.gouv.fr/thematiques/musees/pour-les-professionnels/conserver-et-gerer-les-collections/gerer-les-collections/inventorier-et-recoler-les-collections-des-musees-de-france" target="_blank" rel="noopener">Inventorier et récoler les collections</a><br/>
	</div>
</h3>
<h3>Assistance :
	<div>idéesculture :<br/>
		<a class='button' href="mailto:contact@ideesculture.com">contact@ideesculture.com</a><br/>
	</div>
</h3>
<h3>Documentation utilisateur :
    <p><a class='button' href="https://www.notion.so/ideesculture/Mus-es-de-France-Inventaire-80655394ec1a476196006c2366a8ed57" target="_blank">🏛 Musées de France : Inventaire</a></p>
</h3>
<style>
    #leftNav #widgets h3 {
        padding-top: 20px;
    }
</style>
