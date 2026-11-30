<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    posplus/freezone.php
 * \ingroup posplus
 * \brief   Popup "free product" of TakePOS with the amount typed in the main currency or in the
 *          customer currency of the session (converted at the rate of the POS). Replaces the native
 *          takepos/freezone.php and adds the line through the same core action (invoice.php?action=freezone).
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1'); // Popup loaded in an iframe
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Societe $mysoc
 * @var Translate $langs
 * @var User $user
 */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';
require_once __DIR__.'/lib/posplus.lib.php';

$langs->loadLangs(array('posplus@posplus', 'bills', 'cashdesk'));

// Security: same rules as the native popup, plus the POSPlus setting of the free product
if (!isModEnabled('posplus') || !isModEnabled('takepos')) {
	accessforbidden();
}
if (!$user->hasRight('takepos', 'run') || !getDolGlobalInt('PRODUCTO_LIBRE')) {
	accessforbidden();
}

$place = (GETPOST('place', 'aZ09') ? GETPOST('place', 'aZ09') : '0'); // Id of the table for bar or restaurant
$invoiceid = GETPOSTINT('invoiceid');
$terminal = posplus_get_terminal();

$invoice = new Facture($db);
if ($invoiceid > 0) {
	$ret = $invoice->fetch($invoiceid);
} else {
	$ret = $invoice->fetch(0, '(PROV-POS'.$terminal.'-'.$place.')');
}
if ($ret <= 0 || !posplus_invoice_is_accessible($invoice, $terminal)) {
	$invoice = new Facture($db);
	$invoiceid = 0;
} else {
	$invoiceid = $invoice->id;
}

// Default VAT rate, as in the native popup
$soc = new Societe($db);
if ($invoice->socid > 0) {
	$soc->fetch($invoice->socid);
} else {
	$soc->fetch(getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$terminal));
}
$vatRateDefault = get_default_tva($mysoc, $soc);

// Customer currency of the session and its rate: the same lookup as POSPlus uses to keep the draft
// at the current rate (refreshDraftRate), so the line in that currency is exactly the typed amount.
$maincurrency = $conf->currency;
$sessioncurrency = (!empty($_SESSION['takeposcustomercurrency']) ? $_SESSION['takeposcustomercurrency'] : '');
$rate = 0;
if (isModEnabled('multicurrency') && $sessioncurrency !== '' && $sessioncurrency != $maincurrency) {
	$tmprate = MultiCurrency::getIdAndTxFromCode($db, $sessioncurrency, dol_now());
	if (!empty($tmprate[0]) && (float) $tmprate[1] > 0) {
		$rate = (float) $tmprate[1];
	}
}
$usefx = ($rate > 0);

$amountlabel = $langs->trans(getDolGlobalString('TAKEPOS_CHANGE_PRICE_HT') ? 'AmountHT' : 'AmountTTC');
$mainsymbol = $langs->getCurrencySymbol($maincurrency);
// Separators of the user, as price() resolves them
$decsep = $langs->transnoentitiesnoconv('SeparatorDecimal');
$thousandsep = $langs->transnoentitiesnoconv('SeparatorThousand');
if ($thousandsep == 'None') {
	$thousandsep = '';
} elseif ($thousandsep == 'Space') {
	$thousandsep = ' ';
}
$fxsymbol = ($usefx ? $langs->getCurrencySymbol($sessioncurrency) : '');


/*
 * View
 */

top_htmlhead('', '', 0, 0, array(), array('/takepos/css/pos.css.php'));
?>
<body>
<style>
	.posplus-fz-row { margin-top: 14px; }
	.posplus-fz-label { display: inline-block; min-width: 90px; text-align: right; margin-right: 6px; opacity: 0.8; }
	.posplus-fz-equiv { margin-top: 10px; min-height: 1.4em; font-size: 1.15em; opacity: 0.85; }
	.posplus-fz-rate { font-size: 0.8em; opacity: 0.7; }
	.posplus-fz-error { color: #b00020; margin-top: 8px; min-height: 1.2em; }
	button.item_value.selected { background: #e8f1fb !important; border: 2px solid #0a66c2 !important; color: #0a66c2 !important; font-weight: bold; }
</style>
<script>
	var vatRate = '<?php echo dol_escape_js($vatRateDefault); ?>';
	var posplusFzRate = <?php echo json_encode($rate); ?>;
	var posplusFzMain = { code: '<?php echo dol_escape_js($maincurrency); ?>', symbol: '<?php echo dol_escape_js($mainsymbol); ?>' };
	var posplusFzFx = { code: '<?php echo dol_escape_js($sessioncurrency); ?>', symbol: '<?php echo dol_escape_js($fxsymbol); ?>' };
	var posplusFzDec = '<?php echo dol_escape_js($decsep); ?>';
	var posplusFzThousand = '<?php echo dol_escape_js($thousandsep); ?>';
	var posplusFzCurrency = 'main';	// 'main' or 'fx'

	/**
	 * Read an amount typed with the separators of the user (1.234,56) or with a dot (1234.56)
	 *
	 * @param   {string}    s   Typed text
	 * @return  {number}        Amount, NaN if it is not a number, null if empty
	 */
	function posplusFzParse(s) {
		s = String(s || '').replace(/[\s\u00a0\u202f']/g, '');
		if (s === '') {
			return null;
		}
		var dots = (s.match(/\./g) || []).length;
		var commas = (s.match(/,/g) || []).length;
		if (dots && commas) {
			// 1.250,50 or 1,250.50: the last separator is the decimal one
			var pos = Math.max(s.lastIndexOf('.'), s.lastIndexOf(','));
			s = s.substring(0, pos).replace(/[.,]/g, '') + '.' + s.substring(pos + 1);
		} else if (commas) {
			// 1250,50 (decimal comma); several commas or a comma when the decimal is a dot: thousands
			s = (commas > 1 || posplusFzDec === '.') ? s.replace(/,/g, '') : s.replace(',', '.');
		} else if (dots > 1) {
			s = s.replace(/\./g, '');	// 1.250.000
		}
		// A single dot is the decimal one (dot key of the numeric keypad)
		if (!/^-?\d*\.?\d*$/.test(s) || !/\d/.test(s)) {
			return NaN;
		}
		return parseFloat(s);
	}

	/**
	 * Amount with 2 decimals and the separators of the user
	 *
	 * @param   {number}    n   Amount
	 * @return  {string}
	 */
	function posplusFzFormat(n) {
		var sign = (n < 0 ? -1 : 1);
		var rounded = sign * Math.round((Math.abs(n) + Number.EPSILON) * 100) / 100;
		var parts = rounded.toFixed(2).split('.');
		var neg = parts[0].charAt(0) === '-';
		var ints = (neg ? parts[0].substring(1) : parts[0]).replace(/\B(?=(\d{3})+(?!\d))/g, posplusFzThousand);
		return (neg ? '-' : '') + ints + posplusFzDec + parts[1];
	}

	/**
	 * Choose the currency of the typed amount
	 *
	 * @param   {string}    cur     'main' or 'fx'
	 */
	function posplusFzSetCurrency(cur) {
		posplusFzCurrency = (cur === 'fx' && posplusFzRate > 0) ? 'fx' : 'main';
		jQuery('button.posplus-fz-cur').removeClass('selected');
		jQuery('#posplus-fz-cur-' + posplusFzCurrency).addClass('selected');
		var c = (posplusFzCurrency === 'fx') ? posplusFzFx : posplusFzMain;
		jQuery('#number').attr('placeholder', '<?php echo dol_escape_js($amountlabel); ?> (' + c.symbol + ')');
		try {
			window.localStorage.setItem('posplusFreezoneCurrency', posplusFzCurrency);
		} catch (e) {
			// Storage not available: the choice is not remembered
		}
		posplusFzPreview();
		jQuery('#number').focus();
	}

	/**
	 * Show the amount converted into the other currency
	 */
	function posplusFzPreview() {
		jQuery('#posplus-fz-error').text('');
		if (!(posplusFzRate > 0)) {
			return;
		}
		var v = posplusFzParse(jQuery('#number').val());
		if (v === null || isNaN(v)) {
			jQuery('#posplus-fz-equiv').html('&nbsp;');
			return;
		}
		if (posplusFzCurrency === 'fx') {
			jQuery('#posplus-fz-equiv').text('= ' + posplusFzFormat(v / posplusFzRate) + ' ' + posplusFzMain.symbol);
		} else {
			jQuery('#posplus-fz-equiv').text('= ' + posplusFzFormat(v * posplusFzRate) + ' ' + posplusFzFx.symbol);
		}
	}

	/**
	 * Apply new VAT rate
	 *
	 * @param   {string}    id          VAT id
	 * @param   {string}    rate        VAT rate
	 */
	function ApplyVATRate(id, rate) {
		vatRate = rate;
		jQuery('button.vat_rate').removeClass('selected');
		jQuery('#vat_rate_' + id).addClass('selected');
	}

	/**
	 * Save: the line is added by the core action of TakePOS, always with the amount in the main
	 * currency. An amount in the customer currency is sent divided by the rate with all its decimals,
	 * so the core gives back exactly the typed amount on the line (amount / rate x rate).
	 */
	function Save() {
		var v = posplusFzParse(jQuery('#number').val());
		if (v !== null && isNaN(v)) {
			jQuery('#posplus-fz-error').text('<?php echo dol_escape_js($langs->trans('PosplusFreezoneBadAmount')); ?>');
			jQuery('#number').focus();
			return;
		}
		var number = '';
		var extra = '';
		if (v !== null) {
			number = (posplusFzCurrency === 'fx' && posplusFzRate > 0) ? (v / posplusFzRate).toFixed(10) : String(v);
			if (posplusFzRate > 0) {
				extra = '&posplus_fz_cur=' + encodeURIComponent(posplusFzCurrency) + (posplusFzCurrency === 'fx' ? '&posplus_fz_amount=' + encodeURIComponent((Math.round((Math.abs(v) + Number.EPSILON) * 100) / 100 * (v < 0 ? -1 : 1)).toFixed(2)) : '');
			}
		}
		console.log("POSPlus free product: amount=" + v + " currency=" + posplusFzCurrency + " rate=" + posplusFzRate + " number sent=" + number);
		parent.$("#poslines").load("<?php echo DOL_URL_ROOT; ?>/takepos/invoice.php?action=freezone&token=<?php echo newToken(); ?>&invoiceid=<?php echo (int) $invoiceid; ?>&place=<?php echo urlencode($place); ?>&number=" + encodeURIComponent(number) + "&tva_tx=" + encodeURIComponent(vatRate) + extra, {desc: jQuery("#desc").val()});
		parent.$.colorbox.close();
	}

	jQuery(document).ready(function() {
		var cur = 'main';
		try {
			cur = window.localStorage.getItem('posplusFreezoneCurrency') || 'main';
		} catch (e) {
			cur = 'main';
		}
		if (posplusFzRate > 0) {
			posplusFzSetCurrency(cur);
		}
		jQuery('#number').on('input', posplusFzPreview);
		jQuery('#desc').focus();
	});
</script>

<br>
<center>
<form onsubmit="Save(); return false;">
<input type="text" id="desc" name="desc" class="takepospay" style="width:40%;" placeholder="<?php echo dol_escape_htmltag($langs->trans('Description')); ?>">
<input type="text" id="number" name="number" class="takepospay" style="width:15%;" inputmode="decimal" autocomplete="off" placeholder="<?php echo dol_escape_htmltag($amountlabel.' ('.$mainsymbol.')'); ?>">
<input type="hidden" name="place" value="<?php echo dol_escape_htmltag($place); ?>">
<input type="submit" class="button takepospay clearboth" value="OK">
</form>
<?php
if ($usefx) {
	print '<div class="posplus-fz-row">';
	print '<span class="posplus-fz-label">'.$langs->trans('PosplusCurrency').' :</span>';
	print '<button type="button" class="button item_value posplus-fz-cur selected" id="posplus-fz-cur-main" onclick="posplusFzSetCurrency(\'main\');">'.dol_escape_htmltag($mainsymbol.' '.$maincurrency).'</button>';
	print '<button type="button" class="button item_value posplus-fz-cur" id="posplus-fz-cur-fx" onclick="posplusFzSetCurrency(\'fx\');">'.dol_escape_htmltag($fxsymbol.' '.$sessioncurrency).'</button>';
	print '<div class="posplus-fz-equiv" id="posplus-fz-equiv">&nbsp;</div>';
	print '<div class="posplus-fz-rate">'.$langs->trans('PosplusFreezoneRate', dol_escape_htmltag('1 '.$maincurrency), dol_escape_htmltag(price($rate, 0, $langs, 0, -1, -1).' '.$sessioncurrency)).'</div>';
	print '</div>';
}
print '<div class="posplus-fz-error" id="posplus-fz-error"></div>';

if (!getDolGlobalString('TAKEPOS_USE_DEFAULT_VATRATE_FOR_FREEZONE')) {
	$form = new Form($db);
	$num = $form->load_cache_vatrates("'".$db->escape($mysoc->country_code)."'");
	if ($num > 0) {
		print '<div class="posplus-fz-row">';
		print '<span class="posplus-fz-label">'.$langs->trans('VAT').' :</span>';
		foreach ($form->cache_vatrates as $vatrate) {
			print '<button type="button" class="button item_value vat_rate'.($vatrate['txtva'] == $vatRateDefault ? ' selected' : '').'" id="vat_rate_'.((int) $vatrate['rowid']).'" onclick="ApplyVATRate(\''.((int) $vatrate['rowid']).'\', \''.dol_escape_js($vatrate['txtva']).'\');">'.dol_escape_htmltag($vatrate['txtva']).' %</button>';
		}
		print '</div>';
	}
}
?>
</center>

</body>
</html>
