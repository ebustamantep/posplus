<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026		SuperAdmin
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    posplus/admin/setup.php
 * \ingroup posplus
 * \brief   POSPlus setup page.
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once '../lib/posplus.lib.php';
//require_once "../class/myclass.class.php";

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array("admin", "posplus@posplus"));

// Initialize a technical object to manage hooks of page. Note that conf->hooks_modules contains an array of hook context
/** @var HookManager $hookmanager */
$hookmanager->initHooks(array('posplussetup', 'globalsetup'));

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

// Access control
if (!$user->admin) {
	accessforbidden();
}

if (!class_exists('FormSetup')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
}
$formSetup = new FormSetup($db);

// TakePOS buttons control. Besides hiding the buttons, the module refuses the
// matching actions on the server (hook doActions of takepos/invoice.php).
$formSetup->newItem('DESCUENTO_FACTURA')->setAsYesNo();	// Show/hide the invoice discount button in TakePOS
$formSetup->newItem('MODIFICAR_PRECIO')->setAsYesNo();	// Allow/disable the modify price button in TakePOS
$formSetup->newItem('DESCUENTO_LINEA')->setAsYesNo();	// Allow/disable the line discount button in TakePOS
$formSetup->newItem('VENTA_DIVIDIDA')->setAsYesNo();	// Show/hide the split sale button in TakePOS
$formSetup->newItem('PRODUCTO_LIBRE')->setAsYesNo();	// Show/hide the free zone (free product) button in TakePOS
$formSetup->newItem('POSPLUS_PAYMENT_REF_REQUIRED')->setAsYesNo();	// Ask the reference of every payment but cash
$formSetup->newItem('POSPLUS_NUMPAD_KEYBOARD')->setAsYesNo();	// Physical numeric keypad drives the pad of TakePOS
$formSetup->newItem('POSPLUS_PRODUCT_TOOLTIP')->setAsYesNo();	// Tooltip with ref, barcode and full label on the products

// Cash count by shift (opening, cash in/out, report X / Z)
$formSetup->newItem('PosplusCashCountSection')->setAsTitle();
$formSetup->newItem('POSPLUS_CASHCOUNT')->setAsYesNo();
$formSetup->newItem('POSPLUS_CASHCOUNT_BLIND')->setAsYesNo();

// Customer data printed on the ticket
$formSetup->newItem('PosplusTicketSection')->setAsTitle();
$formSetup->newItem('POSPLUS_TICKET_SHIPPING_ADDRESS')->setAsYesNo();	// Print the shipping address of the customer
// Phones are printed by default: the constant stores "hide" (the on/off switch deletes the
// constant when it is turned off), so it is shown reverted.
$item = $formSetup->newItem('POSPLUS_TICKET_HIDE_PHONES')->setAsYesNo();
$item->fieldParams['revertonoff'] = 1;
$item->nameText = $langs->trans('PosplusTicketPrintPhones');
$formSetup->newItem('POSPLUS_TICKET_BOLD')->setAsYesNo();	// Print the whole ticket in bold (off: ticket as usual)

$setupnotempty = count($formSetup->items);


/*
 * Actions
 */

// For retrocompatibility Dolibarr < 15.0
if (versioncompare(explode('.', DOL_VERSION), array(15)) < 0 && $action == 'update' && !empty($user->admin)) {
	$formSetup->saveConfFromPost();
}

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

// Cash in the foreign currencies: same setup as at the module activation
if ($action == 'setupforeigncash') {
	if (GETPOST('token', 'alpha') !== currentToken()) {
		accessforbidden($langs->trans('PosplusErrorInvalidToken'));
	}
	$msgs = posplus_setup_foreign_cash($db, $user);
	if (empty($msgs)) {
		setEventMessages($langs->trans('PosplusFxAllOk'), null, 'mesgs');
	}
	foreach ($msgs as $m) {
		setEventMessages($m['msg'], null, ($m['type'] == 'info' ? 'mesgs' : ($m['type'] == 'warning' ? 'warnings' : 'errors')));
	}
	header('Location: '.$_SERVER['PHP_SELF']);
	exit;
}

$action = 'edit';


/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title = "POSPlusSetup";

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-posplus page-admin');

// Subheader
$linkback = '<a href="'.dol_escape_htmltag($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.img_picto($langs->trans("BackToModuleList"), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = posplusAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, "posplus@posplus");

// Setup page goes here
echo '<span class="opacitymedium">'.$langs->trans("POSPlusSetupPage").'</span><br><br>';

if (!empty($formSetup->items)) {
	print $formSetup->generateOutput(true);
	print '<br>';
}

if (empty($setupnotempty)) {
	print '<br>'.$langs->trans("NothingToSetup");
}

// Cash in the foreign currencies: what is missing, and a button to set it up
if (isModEnabled('multicurrency') && isModEnabled('bank')) {
	print load_fiche_titre($langs->trans('PosplusFxSection'), '', '');
	print '<span class="opacitymedium">'.$langs->trans('PosplusFxSectionHelp').'</span><br><br>';
	$pending = posplus_setup_foreign_cash($db, $user, true);
	if (empty($pending)) {
		print '<div class="ok">'.img_picto('', 'tick', 'class="pictofixedwidth"').$langs->trans('PosplusFxAllOk').'</div>';
	} else {
		foreach ($pending as $m) {
			print '<div class="'.($m['type'] == 'error' ? 'error' : 'warning').'">'.dol_escape_htmltag($m['msg']).'</div>';
		}
		print '<br><a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=setupforeigncash&token='.newToken().'">'.$langs->trans('PosplusFxRunButton').'</a>';
	}
	print '<br>';
}

// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();
