<?php
/**
 * Created by PhpStorm.
 * User: gautier
 * Date: 08/08/15
 * Time: 09:33
 */

require_once("BaseRegistre.php");
require_once("BienDepose.php");

class RegistreBiensDeposes extends BaseRegistre {

    function __construct($num = null)
    {
        $this->tablename = "inventaire_depot";
        $this->fields = array("numdep","designation");
        $this->numtype = "numdep";
        $this->objectmodel = "BienDepose";

        parent::__construct($num);
    }

}
