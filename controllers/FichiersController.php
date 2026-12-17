<?php
/* ----------------------------------------------------------------------
 * museesDeFrance — téléchargement des fichiers générés par le greffon
 * ----------------------------------------------------------------------
 * Les fichiers produits par le greffon (PV de récolement, tableau de suivi, exports Joconde,
 * registre d'inventaire PDF) vivent sous app/plugins/museesDeFrance/. Ils ne sont plus servis
 * directement par le serveur web : ils passent par ce contrôleur, qui exige une session
 * autorisée à utiliser le greffon et n'ouvre que les répertoires de sortie connus.
 *
 *   index.php/museesDeFrance/Fichiers/Telecharger?f=download/PV_recolement_X.docx
 * ---------------------------------------------------------------------- */

class FichiersController extends ActionController {
	# -------------------------------------------------------
	/** Répertoires de sortie du greffon, relatifs à sa racine */
	const REPERTOIRES = ['download', 'export-joconde', 'tmp'];
	/** Extensions servies, avec leur type MIME */
	const TYPES = [
		'pdf' => 'application/pdf',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'zip' => 'application/zip',
		'txt' => 'text/plain; charset=utf-8',
		'csv' => 'text/csv; charset=utf-8',
		'xml' => 'application/xml',
		'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
	];
	# -------------------------------------------------------
	public function __construct(&$po_request, &$po_response, $pa_view_paths = null) {
		parent::__construct($po_request, $po_response, $pa_view_paths);
		if (!$this->request->isLoggedIn() || !$this->request->user->canDoAction('can_use_recolementsmf_plugin')) {
			$this->response->setRedirect($this->request->config->get('error_display_url') . '/n/2320?r=' . urlencode($this->request->getFullUrlPath()));
			return;
		}
	}
	# -------------------------------------------------------
	/**
	 * Lien vers un fichier généré, pour les vues et contrôleurs du greffon.
	 * @param RequestHTTP $request
	 * @param string $chemin chemin relatif à la racine du greffon, ex. "tmp/inventaire.pdf"
	 */
	public static function url($request, string $chemin) : string {
		return caNavUrl($request, 'museesDeFrance', 'Fichiers', 'Telecharger').'?f='.rawurlencode($chemin);
	}
	# -------------------------------------------------------
	public function Telecharger() {
		if ($this->response->isRedirect()) { return; }
		$racine = realpath(__CA_APP_DIR__.'/plugins/museesDeFrance');
		$demande = (string)$this->request->getParameter('f', pString);
		$chemin = ($racine && strlen($demande)) ? realpath($racine.'/'.ltrim($demande, '/')) : false;

		$ok = false;
		if ($chemin && is_file($chemin) && is_readable($chemin)) {
			foreach (self::REPERTOIRES as $rep) {
				$base = realpath($racine.'/'.$rep);
				if ($base && (strpos($chemin, $base.DIRECTORY_SEPARATOR) === 0)) { $ok = true; break; }
			}
		}
		$ext = strtolower(pathinfo((string)$chemin, PATHINFO_EXTENSION));
		if (!$ok || !isset(self::TYPES[$ext])) {
			$this->response->setHTTPResponseCode(404, 'Not Found');
			$this->response->addContent(_t('Fichier introuvable'));
			return;
		}

		while (ob_get_level() > 0) { ob_end_clean(); }
		header('Content-Type: '.self::TYPES[$ext]);
		header('Content-Length: '.filesize($chemin));
		header('Content-Disposition: attachment; filename="'.str_replace('"', '', basename($chemin)).'"');
		header('X-Content-Type-Options: nosniff');
		header('Cache-Control: private, no-store');
		readfile($chemin);
		exit;
	}
	# -------------------------------------------------------
}
