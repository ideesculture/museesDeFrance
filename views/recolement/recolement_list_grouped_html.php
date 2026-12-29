<h1>Campagnes de récolement</h1>

<?php
$campagnes = $this->getVar('campagnes');
$campagnes_par_rd = $this->getVar('campagnes_par_rd');

if (!isset($campagnes_par_rd) || !$campagnes_par_rd) {
	?>
	<p>Aucune campagne de récolement n'est accessible.</p>
	<p>Si vous avez bien créé des campagnes de récolement mais que celles-ci ne sont pas visibles dans cet écran,
		veuillez <a href="<?php print __CA_URL_ROOT__; ?>/index.php/administrate/maintenance/SearchReindex/Index">réindexer
			la base</a>.</p>
<?php
} else {
	?>
	<style>
		progress {
			display: block;
			width: 140px;
			height: 2em;
			margin: .5em 0;
			border-radius: 5px;
			background-color: #d4d4d4;
		}

		progress::-webkit-progress-bar {
			border-radius: 5px;
			background-color: #d4d4d4;
		}

		progress::-webkit-progress-value {
			border-radius: 5px;
			background-color: #1ab4c8;
			background-size: 40px 40px;
		}

		progress::-moz-progress-bar {
			border-radius: 5px;
			background-color: #1ab4c8;
			background-size: 40px 40px;
			-moz-animation: progress 8s linear infinite;
			animation: progress 8s linear infinite;
		}
	</style>

    <button type="button" id="reload_button" onclick="ajax_stream()";>Rafraîchir</button>
	<script>
	  function ajax_stream()
    {
        console.log("ajax_stream");
				
        if (!window.XMLHttpRequest)
        {
            log_message("Your browser does not support the native XMLHttpRequest object.");
            return;
        }

        try
        {

            var xhr = new XMLHttpRequest();
            xhr.previous_text = '';

            xhr.onerror = function() { log_message("[XHR] Fatal Error."); };
            xhr.onreadystatechange = function()
            {
                try
                {
                    if (xhr.readyState > 2)
                    {

                        var new_response = xhr.responseText;
                        
                        //var result = JSON.parse( new_response );
												//ici, il faut refaire la facade avec les nouvelles infos délivrées par le ajax
												//result.campagnes_par_recolement_decennal
                        window.location.reload();
                    }
                }
                catch (e)
                {
                    //log_message("<b>[XHR] Exception: " + e + "</b>");
                }


            };
            console.log("<?php print __CA_URL_ROOT__; ?>/index.php/museesDeFrance/Recolement/computeInfosAjax");
            
            xhr.open("GET", "<?php print __CA_URL_ROOT__; ?>/index.php/museesDeFrance/Recolement/computeInfosAjax", true);
            xhr.send("Making request...");
        }
        catch (e)
        {
            log_message("<b>[XHR] Exception: " + e + "</b>");
        }
    }
	
	</script>
	
	<script type="text/javascript" src="https://www.gstatic.com/charts/loader.js"></script>
	<script src='<?php print __CA_URL_ROOT__; ?>/assets/jquery/jQueryRotateCompressed.2.2.js'
	        type='text/javascript'></script>
	<script type="text/javascript">google.charts.load("current", {packages: ["corechart"]});</script>

	<?php if ($campagnes_par_rd) {foreach ($campagnes_par_rd as $rd_name => $rd) { ?>
        <?php $i++; ?>
        <h1 id="museesDeFrance_rc<?php _p($i); ?>_h1"
            style="display:block;max-width:730px;background-color:#e6e6e6;border-radius:6px;padding:8px;">
            <span id="museesDeFrance_rc<?php _p($i); ?>_img"> <?php print $rd_name; ?></span>
        </h1>
        <script type="text/javascript">
            $("#museesDeFrance_rc<?php _p($i);?>_h1").click(function () {
                // a chart drawn while its block was folded takes its width once unfolded
                $("#museesDeFrance_rc<?php _p($i);?>").slideToggle(function() { window.dispatchEvent(new Event('resize')); });
                $("#museesDeFrance_rc<?php _p($i);?>_img").rotate({
                    duration: 1000,
                    angle: 0,
                    animateTo: 180
                });
            });
        </script>
        <div id="museesDeFrance_rc<?php _p($i); ?>" style="<?php print ($i != 1 ? "display:none;" : ""); ?>">
            <?php /* IdéesCulture (vicq) 2026-11-25 : pas de graphique sans campagne (Google Charts refuse un tableau
                     réduit à son en-tête), et une fonction de tracé par RD (le nom unique
                     drawChart faisait tracer N fois le dernier graphique). */ ?>
            <?php if (is_array($rd["recolements"] ?? null) && sizeof($rd["recolements"])) { ?>
            <script type="text/javascript">
                google.charts.setOnLoadCallback(drawChart<?php _p($i);?>);
                function drawChart<?php _p($i);?>() {
                    var data<?php _p($i);?> = google.visualization.arrayToDataTable([
                        ['Campagne', 'Récolés', 'À récoler', {role: 'annotation'}],
                        <?php
                        foreach ($rd["recolements"] as $campagne) :
                        ?>
                        [<?php print json_encode(html_entity_decode((string)$campagne["name"], ENT_QUOTES, 'UTF-8'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, <?php print (int) $campagne["recolements_done"]; ?>, <?php print $campagne["recolements_total"] - $campagne["recolements_done"]; ?>, '<?php print $campagne["idno"]; ?>'],
                        <?php
                        endforeach;
                        ?>
                    ]);
                    var element<?php _p($i);?> = document.getElementById('chart_div<?php _p($i);?>');
                    // The axis goes up to the total of the largest campaign, in whole objects
                    var total<?php _p($i);?> = <?php print max(1, ...array_map(fn($c) => (int) $c["recolements_total"], array_values($rd["recolements"]))); ?>;
                    var step<?php _p($i);?> = Math.ceil(total<?php _p($i);?> / 5), ticks<?php _p($i);?> = [];
                    for (var t = 0; t < total<?php _p($i);?>; t += step<?php _p($i);?>) {
                        if (total<?php _p($i);?> - t >= step<?php _p($i);?> / 2) { ticks<?php _p($i);?>.push(t); }
                    }
                    ticks<?php _p($i);?>.push(total<?php _p($i);?>);

                    var options<?php _p($i);?> = {
                        width: Math.min(744, element<?php _p($i);?>.clientWidth || 744),
                        height: 220,
                        legend: {position: 'top', maxLines: 3},
                        bar: {groupWidth: '75%'},
                        isStacked: true,
                        colors: ['#1ab4c8', '#d4d4d4'],
                        chartArea: {left: '3%', top: 30, width: '94%', height: '75%'},
                        hAxis: {
                            viewWindow: {min: 0, max: total<?php _p($i);?>},
                            ticks: ticks<?php _p($i);?>,
                            textStyle: {
                                color: "#595959"
                            },
                            textPosition: 'out',
                            gridlines: {
                                color: "#EEEEEE"
                            },
                            baselineColor: '#EEEEEE'
                        },
                        vAxis: {
                            textPosition: 'none',
                            gridlines: {
                                color: "#EEEEEE"
                            },
                            baselineColor: '#EEEEEE'
                        }
                    };

                    var chart<?php _p($i);?> = new google.visualization.BarChart(element<?php _p($i);?>);
                    chart<?php _p($i);?>.draw(data<?php _p($i);?>, options<?php _p($i);?>);
                    // the tablet is turned: the chart takes the new width
                    var timer<?php _p($i);?> = null, drawn<?php _p($i);?> = options<?php _p($i);?>.width;
                    window.addEventListener('resize', function() {
                        clearTimeout(timer<?php _p($i);?>);
                        timer<?php _p($i);?> = setTimeout(function() {
                            var width = Math.min(744, element<?php _p($i);?>.clientWidth);
                            if (!width || (width === drawn<?php _p($i);?>)) { return; }
                            options<?php _p($i);?>.width = drawn<?php _p($i);?> = width;
                            chart<?php _p($i);?>.draw(data<?php _p($i);?>, options<?php _p($i);?>);
                        }, 200);
                    });
                }
            </script>
            <h2>Suivi graphique</h2>

            <div id="chart_div<?php _p($i); ?>" style="max-width: 744px; height: 220px;"></div>
            <?php } else { ?>
            <h2>Suivi graphique</h2>
            <p><em>Aucune campagne de récolement pour l'instant : le graphique s'affichera dès la première campagne.</em></p>
            <?php } ?>

            <h2>Tableau de progression</h2>
            <table class="listtable">
                <tr>
                    <th></th>
                    <th>Campagne</th>
                    <th>Localisation</th>
                    <th>Type de collection (champ couvert)</th>
                    <th>Dates prévisionnelles</th>
                    <th>Dates effectives</th>
                    <th>Procès verbal</th>
                    <th>Nombre d'objets récolés</th>
                </tr>
                <?php
                if (is_array($rd["recolements"])) {
                    foreach ($rd["recolements"] as $campagne) :
                        ?>
                        <tr>
                            <td>
                                <a href="<?php print __CA_URL_ROOT__; ?>/index.php/editor/occurrences/OccurrenceEditor/Summary/occurrence_id/<?php print $campagne["occurrence_id"]; ?>"
                                   title="Modifier la campagne">
                                    <?php print caNavIcon(__CA_NAV_ICON_EDIT__); ?>
                                </a>
                            </td>
                            <td>
                                <a href="<?php print __CA_URL_ROOT__ . "/index.php/museesDeFrance/Recolement/Pv/?idno=" . $campagne["idno"]; ?>"
                                   title="Accéder aux fiches ou générer le PV">
                                    <?php print $campagne["idno"]; ?> :
                                    <big><?php print $campagne["name"]; ?></big>
                                </a>
                            </td>
                            <td>
                                <?php print $campagne["localisation"]; ?>
                                <small><?php print $campagne["localisation_code"]; ?></small>
                            </td>
                            <td><?php print $campagne["champs"]; ?></td>
                            <td><?php print $campagne["date_campagne_prev"]; ?></td>
                            <td><?php print $campagne["date_campagne"]; ?></td>
                            <td><?php print $campagne["date_campagne_pv"]; ?></td>
                            <td>
                                <?php
                                if ($campagne["recolements_total"] == 0) :
                                    ?>
                                    <span style="float:right;">
									<a class="form-button"
                                       href="<?php print __CA_URL_ROOT__ . "/index.php/museesDeFrance/Recolement/PreparerCampagne/?idno=" . $campagne["idno"]; ?>"
                                       title="Générer des fiches de récolements depuis un ensemble d'objets">
                                        <span class="form-button">Générer les fiches</span>
                                    </a>
								</span>
                                <?php
                                else :
                                    ?>
                                    <a href="<?php print __CA_URL_ROOT__ . "/index.php/museesDeFrance/Recolement/Pv/?idno=" . $campagne["idno"]; ?>"
                                       title="Accéder aux fiches ou générer le PV">
                                        <progress id="avancement"
                                                  value="<?php print (int)$campagne["recolements_done"]; ?>"
                                                  max="<?php print $campagne["recolements_total"]; ?>"></progress>
                                    </a>
                                    <?php print $campagne["recolements_done"]; ?>/<?php print $campagne["recolements_total"]; ?>
                                    <span style="float:right;">
									<a href="<?php print __CA_URL_ROOT__ . "/index.php/museesDeFrance/Recolement/PreparerCampagne/?idno=" . $campagne["idno"]; ?>"
                                       title="Générer des fiches de récolements depuis un ensemble d'objets">
                                        <?php print caNavIcon(__CA_NAV_ICON_ADD__, 2); ?>
                                    </a>
								</span>
                                <?php
                                endif;
                                ?>

                            </td>
                        </tr>
                    <?php

                    endforeach;
                }
                ?>
            </table>
            <a class="form-button"
               href="<?php print __CA_URL_ROOT__; ?>/index.php/museesDeFrance/Recolement/TableauSuivi/?rd_name=<?php print $rd_name; ?>">
	<span class="form-button">
	Générer le tableau de suivi
	</span>
            </a>
        </div>
    <?php
    }}
	?>

<?php } ?>
<div style="height:100px;"></div>

 
