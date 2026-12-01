<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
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
 * \file    htdocs/posplus/class/actions_posplus.class.php
 * \ingroup posplus
 * \brief   Hooks for TakePOS: cash close button and (optionally) showing the price
 *          in the customer currency under the main price of each product in the div5.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

/**
 * Class ActionsPosplus
 */
class ActionsPosplus extends CommonHookActions
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();

	/**
	 * @var mixed[] Hook results.
	 */
	public $results = array();

	/**
	 * @var ?string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * @var int Priority of hook (50 if not defined)
	 */
	public $priority = 50;

	/**
	 * @var ?array<int,bool> Line ids present before an addline/freezone action
	 */
	protected $posplusLineIdsBefore = null;

	/**
	 * @var string Action recorded before core execution ('addline', 'freezone', 'updateprice', or '')
	 */
	protected $posplusPendingAction = '';

	/**
	 * @var int Line id targeted by an updateprice action handled by core
	 */
	protected $posplusUpdatedLineId = 0;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Return the conversion rate for the customer currency selected in the POS,
	 * or 0 if the feature must not be enabled.
	 *
	 * @return float The conversion rate, or 0 if disabled
	 */
	protected function getPosCurrencyRate()
	{
		global $conf;

		$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
		if (!isModEnabled('multicurrency') || $sessioncurrency == '' || $sessioncurrency == $conf->currency) {
			return 0;
		}

		// Same lookup as the one Dolibarr does when a document takes the currency (it honours
		// MULTICURRENCY_USE_RATE_ON_DOCUMENT_DATE), so the list shows the rate of the invoice.
		include_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';
		$tmp = MultiCurrency::getIdAndTxFromCode($this->db, $sessioncurrency, dol_now());
		if (empty($tmp[0])) {
			return 0; // Unknown currency (getIdAndTxFromCode then answers a rate of 1)
		}
		$rate = (float) (isset($tmp[1]) ? $tmp[1] : 0);

		return ($rate > 0 ? $rate : 0);
	}

	/**
	 * Keep the draft POS invoice at the current rate. TakePOS only sets the rate when the
	 * invoice takes the currency, so a draft opened before the rate was updated keeps the
	 * old one, while the list and the screen showed the new one. The amounts in the foreign
	 * currency are recalculated from the ones in the main currency (these do not change).
	 *
	 * @param Facture $invoice The invoice shown in the POS
	 * @return void
	 */
	protected function refreshDraftRate($invoice)
	{
		global $conf, $user;

		if (!is_object($invoice) || empty($invoice->id) || $invoice->element != 'facture' || (int) $invoice->status != $invoice::STATUS_DRAFT) {
			return;
		}
		$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
		if ($sessioncurrency == '' || $invoice->multicurrency_code != $sessioncurrency) {
			return;
		}
		$rate = $this->getPosCurrencyRate();
		if ($rate <= 0 || abs((float) $invoice->multicurrency_tx - $rate) < 0.000000001) {
			return;
		}
		if (empty($invoice->lines)) {
			$invoice->fetch_lines();
		}
		if (!getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT')) {
			dol_include_once('/posplus/lib/posplus.lib.php');
			$res = posplus_set_invoice_currency_ttc($this->db, $invoice, $sessioncurrency, $rate);
			if ($res > 0) {
				$invoice->fetch($invoice->id);
			} else {
				dol_syslog('posplus: refresh of the rate of invoice '.$invoice->id.' failed: '.$invoice->error, LOG_ERR);
			}
			return;
		}
		$this->db->begin();
		$res = $invoice->setMulticurrencyRate($rate, 2);
		if ($res > 0) {
			$this->db->commit();
			$invoice->fetch($invoice->id); // reload the recalculated amounts
		} else {
			$this->db->rollback();
			dol_syslog('posplus: refresh of the rate of invoice '.$invoice->id.' failed: '.$invoice->error, LOG_ERR);
		}
	}

	/**
	 * Convert any open draft TakePOS invoices of the terminal that are not yet in the
	 * session customer currency, before takepos/invoice.php runs core's HT-based
	 * setMulticurrencyCode().
	 *
	 * @param string $terminal TakePOS terminal
	 * @return void
	 */
	protected function syncTerminalDraftsCurrency($terminal)
	{
		global $conf;

		if ($terminal === '' || !isModEnabled('multicurrency') || getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT')) {
			return;
		}
		$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
		if ($sessioncurrency === '') {
			return;
		}
		$rate = ($sessioncurrency == $conf->currency ? 1.0 : $this->getPosCurrencyRate());
		if ($rate <= 0) {
			return;
		}

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		dol_include_once('/posplus/lib/posplus.lib.php');

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."facture";
		$sql .= " WHERE entity IN (".getEntity('invoice').")";
		$sql .= " AND module_source = 'takepos'";
		$sql .= " AND pos_source = '".$this->db->escape($terminal)."'";
		$sql .= " AND fk_statut = ".((int) Facture::STATUS_DRAFT);
		$sql .= " AND (multicurrency_code IS NULL OR multicurrency_code <> '".$this->db->escape($sessioncurrency)."')";
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$draft = new Facture($this->db);
				if ($draft->fetch((int) $obj->rowid) > 0) {
					posplus_set_invoice_currency_ttc($this->db, $draft, $sessioncurrency, $rate);
				}
			}
			$this->db->free($resql);
		}
	}

	/**
	 * actionButtons. Called on the TakePOS frontend to add buttons to the action bar.
	 *
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param CommonObject        $object    The object
	 * @param string              $action    Current action (if set)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success (0 = add buttons, 1 = replace)
	 */
	public function actionButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$langs->load('posplus@posplus');

		if (getDolGlobalInt('POSPLUS_CASHCOUNT')) {
			// Cash count by shift (opening, cash in/out, report X / Z). It replaces the native
			// cash control of TakePOS, so its buttons ("Cash report", "Close the cash control")
			// are removed from the bar: the hook returns 1 (replace) with the native buttons
			// minus those two, followed by the POSPlus ones.
			$menus = array();
			if (!empty($parameters['menus']) && is_array($parameters['menus'])) {
				foreach ($parameters['menus'] as $menu) {
					$menuaction = (isset($menu['action']) ? (string) $menu['action'] : '');
					if (strpos($menuaction, 'CloseCashFence(') === 0 || strpos($menuaction, 'CashReport(') === 0) {
						continue;
					}
					$menus[] = $menu;
				}
			}
			$menus[] = array(
				'title' => '<span class="fa fa-cash-register paddingrightonly"></span><div class="trunc">'.$langs->trans("PosplusCashCount").'</div>',
				'action' => "PosplusCashSession('');",
			);
			$menus[] = array(
				'title' => '<span class="fa fa-exchange-alt paddingrightonly"></span><div class="trunc">'.$langs->trans("PosplusCashMovementTitle").'</div>',
				'action' => "PosplusCashSession('movement');",
			);
			$this->results = array($menus);
			return 1;
		} else {
			$this->results = array(
				array(
					array(
						'title' => '<span class="fa fa-money-bill-wave paddingrightonly"></span><div class="trunc">'.$langs->trans("PosplusCashClose").'</div>',
						'action' => 'PosplusCashClose();',
					),
				),
			);
		}

		return 0;
	}

	/**
	 * addHtmlHeader. Called into <head> by top_htmlhead (context "main"). We inject
	 * the JS needed by the cash close button and, if applicable, the multicurrency
	 * price display. Only when the page is the TakePOS frontend.
	 *
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param CommonObject        $object    The object
	 * @param string              $action    Current action (if set)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function addHtmlHeader($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs;

		$this->resprints = '';

		// Only for the TakePOS frontend page.
		$script = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '';
		if (strpos($script, '/takepos/index.php') === false) {
			return 0;
		}

		$langs->load('posplus@posplus');
		dol_include_once('/posplus/lib/posplus.lib.php');

		$today = posplus_print_date(dol_now(), '%Y-%m-%d'); // date of the operator (not of the hosting)
		$moduleurl = dol_buildpath('/posplus/cashclose.php', 1);
		$payurl = dol_buildpath('/posplus/payplus.php', 1);

		// Cash count by shift: the opening of POSPlus replaces the native one of TakePOS
		// (single currency) and opens by itself when the terminal has no open shift.
		$cashsessionjs = '';
		$terminal = posplus_get_terminal();
		// Sync open draft TakePOS invoices of this terminal to the session currency before
		// takepos/invoice.php loads (avoids core's HT-based setMulticurrencyCode on switch).
		$this->syncTerminalDraftsCurrency($terminal);
		if (getDolGlobalInt('POSPLUS_CASHCOUNT') && $terminal !== '') {
			dol_include_once('/posplus/class/posplussession.class.php');
			$tmpsession = new PosplusCashSession($this->db);
			$needopen = ($tmpsession->fetchOpen($terminal) == 0 && !posplus_get_closed_cashcontrol($this->db, $terminal));
			$cashsessionjs = '$(document).ready(function() {
	window.ControlCashOpening = function() { PosplusCashSession(""); };
	'.($needopen ? 'PosplusCashSession("");' : '').'
});
';
		}

		$this->resprints = '<style>
.productprice-sub {
	font-size: 1em;
	font-weight: normal;
	opacity: 0.9;
	text-align: right;
	padding-top: 1px;
	white-space: nowrap;
}
</style>
<script>
var posplusCashCloseUrl = "'.dol_escape_js($moduleurl).'";
var posplusCashCloseToken = "'.dol_escape_js(currentToken()).'";
var posplusCashCloseToday = "'.dol_escape_js($today).'";

function PosplusCashClose() {
	$.colorbox({href: posplusCashCloseUrl + "?token=" + posplusCashCloseToken + "&date=" + posplusCashCloseToday, width: "80%", height: "80%", transition: "none", iframe: "true", title: "'.dol_escape_js($langs->trans("PosplusCaisseClose")).'"});
}

// Cash count by shift (POSPlus): opening, cash in/out, report X / Z.
var posplusCashSessionUrl = "'.dol_escape_js(dol_buildpath('/posplus/cashsession.php', 1)).'";
function PosplusCashSession(action) {
	$.colorbox({href: posplusCashSessionUrl + (action ? "?action=" + encodeURIComponent(action) + "&token=" + encodeURIComponent(posplusCashCloseToken) : ""), width: "90%", height: "90%", transition: "none", iframe: "true", title: "'.dol_escape_js($langs->trans("PosplusCashCount")).'"});
}

// Replacement of the native "Payment" button by the POSPlus "Pagar" popup.
var posplusPayUrl = "'.dol_escape_js($payurl).'";
var posplusPayToken = "'.dol_escape_js(currentToken()).'";
var posplusPayTitle = "'.dol_escape_js($langs->trans("PosplusPayButton")).'";

// Called by the payplus popup once the invoice is fully paid (the payment is registered by
// POSPlus, so cash boxes of any currency work). Shows the paid invoice through the core
// (invoice link, print buttons, EasyBack return button) and prints the ticket when
// TAKEPOS_AUTO_PRINT_TICKETS is on, as takepos/invoice.php action=valid does.
var posplusInvoiceUrl = "'.dol_escape_js(DOL_URL_ROOT.'/takepos/invoice.php').'";
var posplusAutoPrint = '.(getDolGlobalString('TAKEPOS_AUTO_PRINT_TICKETS') ? 'true' : 'false').';
function PosplusAfterPayment(invoiceid) {
	$.colorbox.close();
	$("#poslines").load(posplusInvoiceUrl + "?action=history&placeid=" + encodeURIComponent(invoiceid) + "&place=" + encodeURIComponent(place) + "&token=" + encodeURIComponent(posplusPayToken), function() {
		$("#invoiceid").val("");
		if (posplusAutoPrint) {
			$("#buttonprint").first().click();
		}
	});
}

function PosplusPayPlus() {
	var invoiceid = $("#invoiceid").val();
	$.colorbox({href: posplusPayUrl + "?place=" + place + "&invoiceid=" + invoiceid + "&token=" + posplusPayToken, width: "80%", height: "90%", transition: "none", iframe: "true", title: posplusPayTitle});
}

// Free product (POSPlus): amount in the main currency or in the customer currency of the session
var posplusFreezoneUrl = "'.dol_escape_js(dol_buildpath('/posplus/freezone.php', 1)).'";
var posplusFreezoneTitle = "'.dol_escape_js($langs->trans("FreeZone")).'";

'.$cashsessionjs.'
$(document).ready(function() {
	// After the native FreeZone() of takepos/index.php is declared: the button opens our popup
	window.FreeZone = function() {
		var invoiceid = $("#invoiceid").val();
		$.colorbox({href: posplusFreezoneUrl + "?place=" + encodeURIComponent(place) + "&invoiceid=" + encodeURIComponent(invoiceid) + "&token=" + encodeURIComponent(posplusPayToken), width: "80%", height: "55%", transition: "none", iframe: "true", title: posplusFreezoneTitle});
	};

	// The native button has onclick="CloseBill();". We point it to our popup, relabel it
	// and style it green so the operator easily spots the payment action.
	var btn = $("button[onclick*=\"CloseBill\"]");
	if (btn.length) {
		btn.attr("onclick", "PosplusPayPlus();");
		btn.html("<span class=\"far fa-money-bill-alt paddingrightonly\"></span><div class=\"trunc\">" + posplusPayTitle + "</div>");
		btn.css("background-color", "#28a745");
		btn.css("color", "#ffffff");
		btn.css("border-color", "#1e7e34");
	}
});
</script>';

		// Multicurrency price display (optional)
		$rate = $this->getPosCurrencyRate();
		if ($rate > 0) {
			$sessioncurrency = $_SESSION["takeposcustomercurrency"];
			$symbol = dol_escape_js($langs->getCurrencySymbol($sessioncurrency));
			$decsep = $langs->transnoentitiesnoconv('SeparatorDecimal');
			$thousandsep = $langs->transnoentitiesnoconv('SeparatorThousand');
			if ($thousandsep == 'None') {
				$thousandsep = '';
			} elseif ($thousandsep == 'Space') {
				$thousandsep = ' ';
			}
			$withTaxJs = (getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') ? 'false' : 'true');

			$this->resprints .= '<script>
var posplusMulticurrencyRate = '.((float) $rate).';
var posplusMulticurrencyCode = "'.dol_escape_js($sessioncurrency).'";
var posplusMulticurrencySymbol = "'.$symbol.'";
var posplusDecSep = "'.dol_escape_js($decsep).'";
var posplusThousandSep = "'.dol_escape_js($thousandsep).'";

function posplusFormatCurrency(amount) {
	if (isNaN(amount)) { return ""; }

	var decCount = 2;
	var nb = Number(amount).toFixed(decCount);
	var parts = nb.split(".");
	var intPart = parts[0];
	var decPart = parts.length > 1 ? parts[1] : "";

	// Thousands separator: dot.
	intPart = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ".");

	// Decimal separator: comma.
	var out = intPart + (decPart ? "," + decPart : "");
	var sym = posplusMulticurrencySymbol || posplusMulticurrencyCode;
	return out + " " + sym;
}

function posplusRound2(amount) {
	var n = Math.abs(amount);
	var sign = (amount < 0 ? -1 : 1);
	if (n < 1e-6) { return 0; }
	if (n < 1e12 && String(n).indexOf("e") < 0) {
		return sign * Number(Math.round(n + "e+2") + "e-2");
	}
	return sign * Math.round((n + 1e-9) * 100) / 100;
}

function posplusParseDisplayedPrice(formattedStr, fallbackNum) {
	if (formattedStr) {
		var tmp = document.createElement("div");
		tmp.innerHTML = String(formattedStr);
		var txt = (tmp.textContent || tmp.innerText || "").replace(/\u00a0/g, " ").trim();
		var m = txt.match(/-?[\d.,\s\x27]+/);
		if (m) {
			var s = m[0].replace(/[\s\x27]/g, "");
			if (posplusDecSep && posplusThousandSep && posplusThousandSep !== posplusDecSep) {
				s = s.split(posplusThousandSep).join("");
			}
			if (posplusDecSep && posplusDecSep !== ".") {
				s = s.split(posplusDecSep).join(".");
			}
			var v = parseFloat(s);
			if (!isNaN(v)) {
				return posplusRound2(v);
			}
		}
	}
	return posplusRound2(fallbackNum);
}

// Amount in the foreign currency of the product tile: uses the exact 2-decimal main
// price displayed on the tile (price_ttc_formated / price_formated) x rate, rounded to
// 2 decimals, so div5, invoice, payment popup and ticket always match.
function posplusConvertPrice(priceHt, priceTtc, withTax, formattedStr) {
	var base = posplusParseDisplayedPrice(formattedStr, (withTax ? priceTtc : priceHt));
	return posplusRound2(base * posplusMulticurrencyRate);
}

function posplusAppendSecondaryPrice(containerId, priceHt, priceTtc, withTax, formattedStr) {
	var el = document.getElementById(containerId);
	if (!el) { return; }

	// Avoid duplicates if the element is filled several times (e.g. re-render).
	if (el.querySelector(".productprice-sub")) { return; }

	var converted = posplusConvertPrice(priceHt, priceTtc, withTax, formattedStr);
	var sub = document.createElement("div");
	sub.className = "productprice-sub";
	sub.setAttribute("data-posplus-ht", String(priceHt));
	sub.setAttribute("data-posplus-ttc", String(priceTtc));
	sub.setAttribute("data-posplus-withtax", withTax ? "1" : "0");
	sub.setAttribute("data-posplus-fmt", formattedStr ? String(formattedStr) : "");
	sub.textContent = posplusFormatCurrency(converted);
	el.appendChild(sub);
}

function posplusSyncGridRate(rate, code, symbol, decSep, thousandSep) {
	if (!(rate > 0)) { return; }
	var changed = (Math.abs(posplusMulticurrencyRate - rate) > 1e-9 || posplusMulticurrencyCode !== code || posplusMulticurrencySymbol !== symbol);
	posplusMulticurrencyRate = rate;
	posplusMulticurrencyCode = code;
	posplusMulticurrencySymbol = symbol;
	if (decSep !== undefined && decSep !== null && decSep !== "") { posplusDecSep = decSep; }
	if (thousandSep !== undefined && thousandSep !== null) { posplusThousandSep = thousandSep; }
	if (!changed) { return; }
	$(".div5 .productprice-sub").each(function() {
		var ht = parseFloat(this.getAttribute("data-posplus-ht"));
		var ttc = parseFloat(this.getAttribute("data-posplus-ttc"));
		var withTax = (this.getAttribute("data-posplus-withtax") !== "0");
		var fmt = this.getAttribute("data-posplus-fmt") || "";
		this.textContent = posplusFormatCurrency(posplusConvertPrice(ht, ttc, withTax, fmt));
	});
}

// Fill secondary prices on category pagination (MoreProducts in takepos/index.php does not
// call the completeJSProductDisplay hook).
$(document).ready(function() {
	var withTax = '.$withTaxJs.';
	$(document).ajaxComplete(function(event, xhr, settings) {
		var url = (settings && settings.url) ? String(settings.url) : "";
		if (url.indexOf("/takepos/ajax/ajax.php") < 0) { return; }
		var issearch = /[?&]action=search(&|$)/.test(url);
		if (!issearch && !/[?&]action=getProducts(&|$)/.test(url)) { return; }

		var data = xhr.responseJSON;
		if (!Array.isArray(data)) {
			try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
		}
		if (!Array.isArray(data)) { return; }

		var byid = {};
		data.forEach(function(p) {
			if (p && p.object !== "thirdparty") {
				var id = (p.id !== undefined && p.id !== null) ? p.id : p.rowid;
				if (id !== undefined && id !== null) { byid[String(id)] = p; }
			}
		});

		$(".div5 div.wrapper2[id^=prodiv]").not(".arrow").each(function() {
			var idx = this.id.substr(6);
			if (!/^[0-9]+$/.test(idx)) { return; }
			var rowid = String($(this).attr("data-rowid") || "");
			if (rowid === "" || String($(this).attr("data-iscat")) === "1") { return; }
			var p = null;
			if (issearch) {
				var slot = data[parseInt(idx, 10)];
				if (slot && String(slot.rowid) === rowid) { p = slot; }
			} else if (byid[rowid]) {
				p = byid[rowid];
			}
			if (p && p.price !== undefined) {
				var fmt = (withTax ? p.price_ttc_formated : p.price_formated);
				posplusAppendSecondaryPrice("proprice" + idx, parseFloat(p.price), parseFloat(p.price_ttc), withTax, fmt);
			}
		});
	});
});
</script>';
		}

		// Show/hide the invoice discount button, enable/disable the modify price and line
		// discount buttons, and hide the split-sale and free-zone buttons.
		// DESCUENTO_FACTURA = 1 -> show the invoice discount button, 0 -> hide it.
		// MODIFICAR_PRECIO = 1 -> price modifiable, 0 -> show it but disabled.
		// DESCUENTO_LINEA = 1 -> line discount enabled, 0 -> show it but disabled.
		// VENTA_DIVIDIDA = 1 -> show split sale button, 0 -> hide it.
		// PRODUCTO_LIBRE = 1 -> show free zone button, 0 -> hide it.
		$showdiscount = getDolGlobalInt('DESCUENTO_FACTURA', 0);
		$enableprice = getDolGlobalInt('MODIFICAR_PRECIO', 0);
		$enablelinediscount = getDolGlobalInt('DESCUENTO_LINEA', 0);
		$showsplit = getDolGlobalInt('VENTA_DIVIDIDA', 0);
		$showfreezone = getDolGlobalInt('PRODUCTO_LIBRE', 0);

		$this->resprints .= '<script>
$(document).ready(function() {
	// Invoice discount button (added by core in the action menu with Reduction()).
	var discountAfter = '.(($showdiscount) ? 'true' : 'false').';
	if (!discountAfter) {
		$("button[onclick*=\"Reduction\"]").hide();
	}

	function disableBtn(sel, enabled) {
		var btn = $(sel);
		if (btn.length) {
			if (enabled) {
				btn.prop("disabled", false);
				btn.css("opacity", "");
			} else {
				btn.prop("disabled", true);
				btn.css("opacity", "0.4");
			}
		}
	}

	// Modify price button (id="price" in the numpad).
	disableBtn("#price", '.(($enableprice) ? 'true' : 'false').');

	// Line discount button (id="reduction" in the numpad).
	disableBtn("#reduction", '.(($enablelinediscount) ? 'true' : 'false').');

	// Split sale button (core action Split()).
	var splitAfter = '.(($showsplit) ? 'true' : 'false').';
	if (!splitAfter) {
		$("button[onclick*=\"Split()\"]").hide();
	}

	// Free zone (free product) button (core action FreeZone()).
	var freezoneAfter = '.(($showfreezone) ? 'true' : 'false').';
	if (!freezoneAfter) {
		$("button[onclick*=\"FreeZone()\"]").hide();
	}
});
</script>';

		if (getDolGlobalInt('POSPLUS_NUMPAD_KEYBOARD', 1)) {
			$this->resprints .= $this->getNumpadKeyboardJs();
		}

		if (getDolGlobalInt('POSPLUS_PRODUCT_TOOLTIP', 1)) {
			$this->resprints .= $this->getProductTooltipJs();
		}

		return 0;
	}

	/**
	 * JS that puts on each product of the grid of TakePOS a tooltip with the reference, the
	 * barcode and the full label (the label of the tile is cut by its size). The core only
	 * sets "Ref - Barcode" on the image, and not when changing page (MoreProducts), so the
	 * tooltip is built from the answers of takepos/ajax/ajax.php (getProducts and search):
	 * the ajaxComplete event comes after the core has filled the tiles, whatever the caller.
	 *
	 * @return string HTML with the script
	 */
	private function getProductTooltipJs()
	{
		global $langs;

		$langs->loadLangs(array('main', 'products'));

		$ref = dol_escape_js($langs->transnoentities('Ref').':');
		$barcode = dol_escape_js($langs->transnoentities('Barcode').':');
		$label = dol_escape_js($langs->transnoentities('Label').':');

		return '<script>
$(document).ready(function() {
	function posplusProductTip(p) {
		if (!p || p.object === "thirdparty") { return ""; }
		var txt = function(v) { return (v === undefined || v === null) ? "" : String(v); };
		var barcode = txt(p.barcode);
		return "'.$ref.' " + txt(p.ref) + "\n'.$barcode.' " + (barcode !== "" ? barcode : "-") + "\n'.$label.' " + txt(p.label);
	}

	function posplusSetProductTip(idx, text) {
		$("#prodiv" + idx + ", #proimg" + idx + ", #probutton" + idx).attr("title", text);
	}

	$(document).ajaxComplete(function(event, xhr, settings) {
		var url = (settings && settings.url) ? String(settings.url) : "";
		if (url.indexOf("/takepos/ajax/ajax.php") < 0) { return; }
		var issearch = /[?&]action=search(&|$)/.test(url);
		if (!issearch && !/[?&]action=getProducts(&|$)/.test(url)) { return; }

		var data = xhr.responseJSON;
		if (!Array.isArray(data)) {
			try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
		}
		if (!Array.isArray(data)) { return; }

		var byid = {};
		data.forEach(function(p) {
			if (p && p.object !== "thirdparty") {
				var id = (p.id !== undefined && p.id !== null) ? p.id : p.rowid;
				if (id !== undefined && id !== null) { byid[String(id)] = p; }
			}
		});

		$(".div5 div.wrapper2[id^=prodiv]").not(".arrow").each(function() {
			var idx = this.id.substr(6);
			if (!/^[0-9]+$/.test(idx)) { return; }
			var rowid = String($(this).attr("data-rowid") || "");
			if (rowid === "" || String($(this).attr("data-iscat")) === "1") {
				posplusSetProductTip(idx, ""); // empty slot or category
				return;
			}
			var p = null;
			if (issearch) {
				var slot = data[parseInt(idx, 10)]; // the search fills slot i with result i
				if (slot && String(slot.rowid) === rowid) { p = slot; }
			} else if (byid[rowid]) {
				p = byid[rowid];
			}
			if (p) {
				posplusSetProductTip(idx, posplusProductTip(p));
			}
		});
	});
});
</script>';
	}

	/**
	 * JS that lets the physical numeric keypad drive the on-screen pad of TakePOS (function
	 * Edit() of takepos/index.php) on the selected line. Only the keys of the numeric keypad
	 * (event.code Numpad...) are used: the digits of the top row stay for the search field,
	 * so the barcode scanner and the search by reference work as before. The keys are taken
	 * only when a line is selected, the search field is empty and no popup is open.
	 *   0-9 .   type the number          Enter   confirm (quantity, price or discount)
	 *   +       quantity                 *       price (when allowed)
	 *   /       line discount (allowed)  Backspace  delete the last digit    Esc  cancel
	 *
	 * @return string HTML with the script
	 */
	private function getNumpadKeyboardJs()
	{
		global $langs;

		$hint = dol_escape_js($langs->trans('PosplusNumpadKeyHint'));

		return '<script>
$(document).ready(function() {
	// Show the key of each action on the buttons of the pad.
	$("#qty").attr("title", "'.$hint.' +");
	$("#price").attr("title", "'.$hint.' *");
	$("#reduction").attr("title", "'.$hint.' /");

	var posplusNumpadHandled = {};

	function posplusNumpadTargetOk(t) {
		if (!t || !t.tagName) { return true; }
		if (t.id === "search") { return $(t).val() === ""; } // a search being typed keeps its keys
		var tag = t.tagName.toLowerCase();
		if (tag === "input" || tag === "textarea" || tag === "select" || t.isContentEditable) { return false; }
		return true;
	}

	function posplusNumpadAllowed(sel) {
		var btn = $(sel);
		return btn.length > 0 && !btn.prop("disabled") && btn.is(":visible");
	}

	// Returns the function to run for the key, or null to leave the key to the browser.
	function posplusNumpadAction(e) {
		if (e.ctrlKey || e.altKey || e.metaKey || e.isComposing) { return null; } // Alt+numpad = character codes
		if (typeof Edit !== "function" || typeof editnumber === "undefined") { return null; }
		if (typeof selectedline === "undefined" || !(parseInt(selectedline, 10) > 0)) { return null; }
		if ($("#colorbox").is(":visible")) { return null; }
		if (!posplusNumpadTargetOk(e.target)) { return null; }

		var code = e.code || "";
		var pending = (editnumber !== "");

		if (code.indexOf("Numpad") === 0 && /^[0-9]$/.test(e.key)) {
			return function() { Edit(e.key); };
		}
		if ((code === "NumpadDecimal" || code === "NumpadComma") && (e.key === "." || e.key === ",")) {
			return function() { if (editnumber.indexOf(".") < 0) { Edit("."); } };
		}
		if ((code === "NumpadEnter" || e.key === "Enter") && pending) {
			return function() {
				Edit(editaction);
				editaction = "qty"; // the next number typed is a quantity again
			};
		}
		if (code === "NumpadAdd") {
			return function() { Edit("qty"); };
		}
		if (code === "NumpadMultiply" && posplusNumpadAllowed("#price")) {
			return function() { Edit("p"); };
		}
		if (code === "NumpadDivide" && posplusNumpadAllowed("#reduction")) {
			return function() { Edit("r"); };
		}
		if (e.key === "Backspace" && pending) {
			return function() { editnumber = editnumber.slice(0, -1); Edit(""); };
		}
		if (e.key === "Escape" && (pending || editaction !== "qty")) {
			return function() { Edit("c"); editaction = "qty"; };
		}
		return null;
	}

	// Capture phase: the key must not reach the search field (its onkeyup would search).
	document.addEventListener("keydown", function(e) {
		var action = posplusNumpadAction(e);
		if (action === null) { return; }
		e.preventDefault();
		e.stopPropagation();
		posplusNumpadHandled[e.code] = true;
		action();
	}, true);
	document.addEventListener("keyup", function(e) {
		if (posplusNumpadHandled[e.code]) {
			delete posplusNumpadHandled[e.code];
			e.preventDefault();
			e.stopPropagation();
		}
	}, true);
});
</script>';
	}

	/**
	 * completeJSProductDisplay. Called for each product displayed in the div5
	 * (context "takeposfrontend"). $this->resprints is output as raw JS inside the
	 * product display loop, right after the main price is rendered. We append the
	 * price converted to the customer currency.
	 *
	 * @param array<string,mixed> $parameters Hook metadata ('caller' is 'loadProducts' or 'search2')
	 * @param CommonObject        $object    The object
	 * @param string              $action    Current action (if set)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function completeJSProductDisplay($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		$this->resprints = '';

		if (!isset($parameters['caller'])) {
			return 0;
		}

		$rate = $this->getPosCurrencyRate();
		if ($rate <= 0) {
			return 0;
		}

		// In category loading the div index is 'ishow' and the data index is 'idata';
		// in search both are 'i'. We reuse them so the hook works in both cases.
		$divIndex = ($parameters['caller'] == 'search2') ? 'i' : 'ishow';
		$dataIndex = ($parameters['caller'] == 'search2') ? 'i' : 'idata';

		$withTax = (getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') ? 'false' : 'true');
		$fmtKey = (getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') ? 'price_formated' : 'price_ttc_formated');

		$this->resprints = '
		if (typeof '.$dataIndex.' !== "undefined" && data['.$dataIndex.'] && data['.$dataIndex.']["price"] !== undefined) {
			posplusAppendSecondaryPrice("proprice"+'.$divIndex.', parseFloat(data['.$dataIndex.']["price"]), parseFloat(data['.$dataIndex.']["price_ttc"]), '.$withTax.', data['.$dataIndex.']["'.$fmtKey.'"]);
		}';

		return 0;
	}

	/**
	 * JS that puts in the TakePOS invoice the amounts in the customer currency stored on the
	 * invoice. The core shows "total in main currency x current rate": the total is already
	 * rounded to cents of the main currency (2.67 $ x 889.40 = 2374.70 instead of 2372.92)
	 * and the rate may not be the one of the invoice, so the screen did not match the payment
	 * popup nor the ticket, which use the amounts of the invoice.
	 *
	 * @param Facture $invoice The invoice shown
	 * @return string HTML (script) or ''
	 */
	protected function getInvoiceForeignAmountsJs($invoice)
	{
		global $conf;

		$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
		if (!isModEnabled('multicurrency') || $sessioncurrency == '' || $sessioncurrency == $conf->currency) {
			return ''; // The core shows no amount in the customer currency
		}
		if (empty($invoice->id) || $invoice->multicurrency_code != $sessioncurrency || (float) $invoice->multicurrency_tx <= 0) {
			return '';
		}

		$fmt = function ($amount) use ($sessioncurrency) {
			return '('.price(price2num($amount, 'MT')).' '.$sessioncurrency.')';
		};
		$data = array(
			'total' => array($fmt($invoice->multicurrency_total_ht), $fmt($invoice->multicurrency_total_ttc)),
			'lines' => array(),
		);
		if (!empty($invoice->lines)) {
			foreach ($invoice->lines as $line) {
				$data['lines'][(string) $line->id] = array($fmt($line->multicurrency_total_ht), $fmt($line->multicurrency_total_ttc));
			}
		}
		$jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

		return '<script>
	$(document).ready(function() {
		var mc = '.json_encode($data, $jsonflags).';
		var showht = '.(getDolGlobalString('TAKEPOS_SHOW_HT') ? 'true' : 'false').';
		// Spans of the core with the amount in the customer currency (italic, "(... CUR)")
		function posplusMcSpans(scope) {
			return $(scope).find("span[id=\"linecolht-span-total\"]").filter(function() { return this.style.fontStyle === "italic"; });
		}
		function posplusMcSet(spans, vals) {
			// [HT, TTC] when the core shows both columns, [TTC] otherwise
			var order = (showht ? [0, 1] : [1]);
			spans.each(function(i) { if (i < order.length) { $(this).text(vals[order[i]]); } });
		}
		var table = $("table.postablelines");
		posplusMcSet(posplusMcSpans(table).filter(function() { return !$(this).closest("tr.posinvoiceline").length; }), mc.total);
		$.each(mc.lines, function(id, vals) {
			posplusMcSet(posplusMcSpans(table.find("tr.posinvoiceline").filter(function() { return this.id === id; })), vals);
		});
	});
	</script>';
	}

	/**
	 * JS that removes the quantity printed twice in the lines of the TakePOS invoice. When the
	 * stock of the line is shown, the takepos/invoice.php of this installation prints the qty
	 * at the start of the cell and again before the stock, glued together: a qty of 1 reads
	 * "11", a qty of 2 reads "22". The text is only changed when it is exactly the qty twice,
	 * so a core without the defect is left untouched.
	 *
	 * @param Facture $invoice The invoice shown
	 * @return string HTML (script) or ''
	 */
	protected function getInvoiceQtyFixJs($invoice)
	{
		if (!isModEnabled('stock') || getDolGlobalString('TAKEPOS_HIDE_STOCK_ON_LINE') || empty($invoice->lines)) {
			return ''; // The core does not show the stock on the lines
		}

		$qtys = array();
		foreach ($invoice->lines as $line) {
			if ($line->fk_product > 0) {
				$qtys[(string) $line->id] = (string) $line->qty; // as the core prints it
			}
		}
		if (empty($qtys)) {
			return '';
		}
		$jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

		return '<script>
	$(document).ready(function() {
		var qtys = '.json_encode($qtys, $jsonflags).';
		$("table.postablelines tr.posinvoiceline").each(function() {
			var qty = (Object.prototype.hasOwnProperty.call(qtys, this.id) ? qtys[this.id] : null);
			if (qty === null) { return; }
			// Cell of the qty: the one with the stock block "(stock)"
			$(this).children("td").has("span.opacitylow").each(function() {
				var node = this.firstChild;
				if (!node || node.nodeType !== 3) { return; }
				var m = node.nodeValue.match(/^(\s*)(\S+?)([\s ]*)$/);
				if (m && m[2] === qty + qty) {
					node.nodeValue = m[1] + qty + m[3];
				}
			});
		});
	});
	</script>';
	}

	/**
	 * completeTakePosInvoiceHeader. Called on the TakePOS invoice header (context
	 * "takeposinvoice"). We rewrite the customer block (#customerandsales) so it
	 * shows the full customer name and, on a second line, the intracommunity VAT
	 * number, without touching the core file.
	 *
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param CommonObject        $object    The invoice object
	 * @param string              $action    Current action (if set)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function completeTakePosInvoiceHeader($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $langs, $conf, $mysoc, $user;

		$this->resprints = '';

		if (!is_object($object) || empty($object->element) || $object->element != 'facture') {
			return 0;
		}

		// Sync newly added/updated TakePOS lines to exact TTC main & foreign amounts before rendering
		if (!getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') && (int) $object->status == $object::STATUS_DRAFT && !empty($object->id)) {
			dol_include_once('/posplus/lib/posplus.lib.php');
			$changed = false;

			// Normalize newly added catalog product lines from displayed 2-decimal TTC price so qty > 1
			// on HT-priced products (e.g. 3 x $2.67 = $8.01, not 3 x 2.30 * 1.16 = $8.00) matches div5.
			if ($this->posplusLineIdsBefore !== null && $this->posplusPendingAction === 'addline' && !GETPOSTINT('ofppres') && !empty($object->lines)) {
				require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
				require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
				$customer = new Societe($this->db);
				if ((int) $object->socid > 0 && $customer->fetch((int) $object->socid) > 0) {
					foreach ($object->lines as $newline) {
						if (!empty($this->posplusLineIdsBefore[(int) $newline->id]) || empty($newline->fk_product) || !empty($newline->fk_remise_except)) {
							continue;
						}
						$prod = new Product($this->db);
						if ($prod->fetch((int) $newline->fk_product) > 0) {
							$dataprice = $prod->getSellPrice($mysoc, $customer, 0);
							if (abs((float) $newline->subprice - (float) $dataprice['pu_ht']) < 0.0001) {
								$prod_ttc_2dec = (float) price2num($dataprice['pu_ttc'], 'MT');
								$factor = (float) $newline->qty * (1 - ((float) $newline->remise_percent / 100));
								$expected_ttc = (float) price2num($prod_ttc_2dec * $factor, 'MT');
								if ($prod_ttc_2dec > 0 && abs((float) $newline->total_ttc - $expected_ttc) >= 0.005) {
									if ($this->updateLineFromTtc($object, $newline, $newline->qty, $newline->remise_percent, $prod_ttc_2dec) > 0) {
										$changed = true;
									}
								}
							}
						}
					}
					if ($changed) {
						$object->fetch($object->id);
						$changed = false;
					}
				}
			}

			if (isModEnabled('multicurrency')) {
				$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
				if ($this->posplusPendingAction === 'freezone' && $sessioncurrency !== '' && $sessioncurrency != $conf->currency && $object->multicurrency_code != $sessioncurrency) {
					$rate = $this->getPosCurrencyRate();
					if ($rate > 0 && posplus_set_invoice_currency_ttc($this->db, $object, $sessioncurrency, $rate) > 0) {
						$changed = true;
					}
				}
				if ($object->multicurrency_code && $object->multicurrency_code != $conf->currency && (float) $object->multicurrency_tx > 0 && !empty($object->lines)) {
					if ($this->posplusPendingAction === 'freezone' && $this->posplusLineIdsBefore !== null) {
						$usefx = (GETPOST('posplus_fz_cur', 'aZ09') === 'fx' && GETPOST('posplus_fz_amount', 'alpha') !== '');
						$fzamount = ($usefx ? (float) price2num(GETPOST('posplus_fz_amount', 'alpha'), 'MT') : null);
						foreach ($object->lines as $newline) {
							if (empty($this->posplusLineIdsBefore[(int) $newline->id])) {
								if (posplus_sync_line_ttc($this->db, $object, $newline, $fzamount) > 0) {
									$changed = true;
								}
							}
						}
					} elseif ($this->posplusPendingAction === 'updateprice' && $this->posplusUpdatedLineId > 0) {
						foreach ($object->lines as $updline) {
							if ((int) $updline->id === (int) $this->posplusUpdatedLineId && posplus_sync_line_ttc($this->db, $object, $updline) > 0) {
								$changed = true;
							}
						}
					}
					if (posplus_sync_draft_product_lines_ttc($this->db, $object) > 0) {
						$changed = true;
					}
				}
			}

			if ($changed) {
				$object->fetch($object->id);
			}
			$this->posplusLineIdsBefore = null;
			$this->posplusPendingAction = '';
			$this->posplusUpdatedLineId = 0;
		}

		// Keep div5 rate in sync with div1 if rate changed in background without reloading index.php
		$liverate = $this->getPosCurrencyRate();
		if ($liverate > 0 && !empty($_SESSION["takeposcustomercurrency"])) {
			$scur = $_SESSION["takeposcustomercurrency"];
			$ssym = $langs->getCurrencySymbol($scur);
			$sdec = $langs->transnoentitiesnoconv('SeparatorDecimal');
			$stho = $langs->transnoentitiesnoconv('SeparatorThousand');
			if ($stho == 'None') {
				$stho = '';
			} elseif ($stho == 'Space') {
				$stho = ' ';
			}
			$jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
			$this->resprints .= '<script>if (typeof window.posplusSyncGridRate === "function") { window.posplusSyncGridRate('.((float) $liverate).', '.json_encode((string) $scur, $jsonflags).', '.json_encode((string) $ssym, $jsonflags).', '.json_encode((string) $sdec, $jsonflags).', '.json_encode((string) $stho, $jsonflags).'); }</script>';
		}

		$this->resprints .= $this->getInvoiceForeignAmountsJs($object);
		$this->resprints .= $this->getInvoiceQtyFixJs($object);

		// Load the module translation file so the intra label is translated.
		$langs->load('posplus@posplus');

		// Only if a real customer is set (not the generic POS thirdparty).
		$constforcompanyid = 'CASHDESK_ID_THIRDPARTY'.(empty($_SESSION['takeposterminal']) ? '1' : $_SESSION['takeposterminal']);
		$genericid = getDolGlobalInt($constforcompanyid);
		if (empty($object->socid) || (int) $object->socid == (int) $genericid) {
			return 0;
		}

		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$soc = new Societe($db);
		if ($soc->fetch($object->socid) <= 0) {
			return 0;
		}

		$name = $soc->name;
		$intra = trim($soc->tva_intra);
		// Native translation for the local tax id (CI/RIF in es_VE). The key is the native
		// ProfId1ES from the es_VE companies.lang file (do not add a new custom key).
		$intralabel = $langs->transnoentities('ProfId1ES');

		// The customer data is user input: it is passed as JSON safe inside <script> (HEX
		// flags) and inserted with .text(), never as HTML.
		$jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$this->resprints .= '<script>
	$(document).ready(function() {
		var cs = $("#customerandsales");
		if (!cs.length) { return; }
		var pname = '.json_encode((string) $name, $jsonflags).';
		var pintra = '.json_encode((string) $intra, $jsonflags).';
		var pintralabel = '.json_encode((string) $intralabel, $jsonflags).';
		var link = $(\'<a class="valignmiddle" id="customer" onclick="Customer();" style="line-height:1.15; display:inline-block;"></a>\');
		var body = $("<span></span>").append($("<b></b>").text(pname));
		if (pintra) {
			body.append("<br>").append($(\'<span style="font-size:0.8em; opacity:0.85;"></span>\').text(pintralabel + ": " + pintra));
		}
		link.append(\'<span class="fas fa-building paddingrightonly"></span>\').append(body);
		cs.empty().append(link);
	});
	</script>';

		return 0;
	}

	/**
	 * doActions. Called by takepos/invoice.php (context "takeposinvoice") before any
	 * action. Enforces on the SERVER the TakePOS buttons disabled in the POSPlus setup:
	 * hiding them in the browser is not enough, the URL can still be called.
	 *
	 * @param array<string,mixed> $parameters  Hook metadata
	 * @param CommonObject        $object      The invoice
	 * @param string              $action      Current action (set to '' when refused)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$contexts = explode(':', isset($parameters['context']) ? $parameters['context'] : '');
		if (!in_array('takeposinvoice', $contexts)) {
			return 0;
		}

		// Draft at the current rate before any action and display (see refreshDraftRate)
		$this->refreshDraftRate($object);

		if (empty($action)) {
			return 0;
		}

		$refused = false;
		if ($action == 'updateprice' && !getDolGlobalInt('MODIFICAR_PRECIO')) {
			$refused = true;
		} elseif ($action == 'updatereduction' && !getDolGlobalInt('DESCUENTO_LINEA')) {
			$refused = true;
		} elseif ($action == 'update_reduction_global' && !getDolGlobalInt('DESCUENTO_FACTURA')) {
			$refused = true;
		} elseif ($action == 'freezone') {
			// The invoice discount "by amount" (takepos/reduction.php) is a free zone line
			// with a negative amount: it depends on the invoice discount setting.
			if ((float) GETPOST('number', 'alpha') < 0) {
				$refused = !getDolGlobalInt('DESCUENTO_FACTURA');
			} else {
				$refused = !getDolGlobalInt('PRODUCTO_LIBRE');
			}
		}

		if ($refused) {
			$langs->load('posplus@posplus');
			dol_syslog('posplus: action '.$action.' refused by POSPlus setup', LOG_WARNING);
			dol_htmloutput_errors($langs->trans('PosplusErrorActionDisabled'), array(), 1);
			$action = '';
			return 0;
		}

		// TTC-exact line handling when TAKEPOS_CHANGE_PRICE_HT is disabled:
		// core calls updateline(..., $line->subprice, ..., 'HT') for grouping, qty and discounts,
		// which degrades TTC amounts when MAIN_MAX_DECIMALS_UNIT is 2.
		if (!getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT')) {
			if ($action == 'freezone') {
				$this->posplusLineIdsBefore = array();
				if (is_object($object) && !empty($object->id) && !empty($object->lines)) {
					foreach ($object->lines as $l) {
						$this->posplusLineIdsBefore[(int) $l->id] = true;
					}
				}
				$this->posplusPendingAction = 'freezone';
			} elseif ($action == 'updateprice') {
				$this->posplusPendingAction = 'updateprice';
				$this->posplusUpdatedLineId = GETPOSTINT('idline');
			} elseif (in_array($action, array('addline', 'updateqty', 'updatereduction', 'update_reduction_global')) && is_object($object) && !empty($object->id) && (int) $object->status == $object::STATUS_DRAFT) {
				$this->handleTtcLineAction($object, $action);
			}
		}

		return 0;
	}

	/**
	 * changeRoundingMode. Called inside CommonObject::update_price() (context "takeposinvoice").
	 * Returning 1 skips CommonObject's HT-based line recalculation (Warn2), which corrupts
	 * TTC-priced lines (e.g. 0.40 $ -> 0.39 $, 400 Bs -> 394.40 Bs) when MAIN_MAX_DECIMALS_UNIT=2.
	 *
	 * @param array<string,mixed> $parameters  Hook metadata
	 * @param CommonObject        $object      The invoice
	 * @param string              $action      Current action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int 0 to keep core check, 1 to skip HT-based recalculation
	 */
	public function changeRoundingMode($parameters, &$object, &$action, $hookmanager)
	{
		if (is_object($object) && !empty($object->element) && $object->element == 'facture' && !empty($object->module_source) && $object->module_source == 'takepos' && !getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT')) {
			return 1;
		}
		return 0;
	}

	/**
	 * completeTakePosAddLine. Called right before takepos/invoice.php inserts a new product line.
	 * Sets the customer currency on a newly created draft (placeid == 0) before line 1 is added,
	 * and records existing line ids so completeTakePosInvoiceHeader can sync the new line from TTC.
	 *
	 * @param array<string,mixed> $parameters  Hook metadata
	 * @param CommonObject        $object      The invoice
	 * @param string              $action      Current action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function completeTakePosAddLine($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		if (getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') || !is_object($object) || empty($object->id)) {
			return 0;
		}

		$this->posplusLineIdsBefore = array();
		if (!empty($object->lines)) {
			foreach ($object->lines as $l) {
				$this->posplusLineIdsBefore[(int) $l->id] = true;
			}
		}
		$this->posplusPendingAction = 'addline';

		if (isModEnabled('multicurrency')) {
			$sessioncurrency = (!empty($_SESSION["takeposcustomercurrency"]) ? $_SESSION["takeposcustomercurrency"] : '');
			if ($sessioncurrency !== '' && $sessioncurrency != $conf->currency && $object->multicurrency_code != $sessioncurrency) {
				$rate = $this->getPosCurrencyRate();
				if ($rate > 0) {
					dol_include_once('/posplus/lib/posplus.lib.php');
					posplus_set_invoice_currency_ttc($this->db, $object, $sessioncurrency, $rate);
				}
			}
		}

		return 0;
	}

	/**
	 * Update an existing TakePOS line from its TTC unit price (instead of core's HT subprice)
	 * so quantities, discounts and product grouping preserve exact main and foreign TTC totals.
	 *
	 * @param Facture      $invoice           Draft invoice
	 * @param FactureLigne $line              Line to update
	 * @param float        $newQty            New quantity
	 * @param float        $newRemisePercent  New discount percentage
	 * @param ?float       $overridePuTtcMain Optional explicit main-currency TTC unit price
	 * @return int                            >0 if OK, <0 if KO
	 */
	protected function updateLineFromTtc($invoice, $line, $newQty, $newRemisePercent, $overridePuTtcMain = null)
	{
		global $conf, $mysoc;

		$factor = (float) $line->qty * (1 - ((float) $line->remise_percent / 100));
		if ($overridePuTtcMain !== null) {
			$pu_ttc_main = (float) $overridePuTtcMain;
		} else {
			$pu_ttc_main = (abs($factor) > 0.000000001 ? ((float) $line->total_ttc / $factor) : 0.0);

			if (!empty($line->fk_product)) {
				require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
				require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
				$prod = new Product($this->db);
				$customer = new Societe($this->db);
				if ($prod->fetch((int) $line->fk_product) > 0 && $customer->fetch((int) $invoice->socid) > 0) {
					$dataprice = $prod->getSellPrice($mysoc, $customer, 0);
					$prod_ttc = (float) price2num($dataprice['pu_ttc'], 'MT');
					$expected = (float) price2num($prod_ttc * $factor, 'MT');
					if (abs((float) $line->total_ttc - $expected) < 0.005) {
						$pu_ttc_main = $prod_ttc;
					}
				}
			}
		}

		$pu_ttc_mc = 0.0;
		$fxTargetMc = null;
		$hasForeign = ((float) $invoice->multicurrency_tx > 0 && $invoice->multicurrency_code && $invoice->multicurrency_code != $conf->currency);
		if ($hasForeign) {
			$derivedFromMain = (float) price2num((float) $line->total_ttc * (float) $invoice->multicurrency_tx, 'MT', 1);
			if (empty($line->fk_product) && abs((float) $line->multicurrency_total_ttc) > 0 && abs($factor) > 0.000000001 && abs((float) $line->multicurrency_total_ttc - $derivedFromMain) >= 0.005) {
				// Preserve exact foreign amount entered on a foreign-currency freezone line
				$pu_ttc_mc = (float) $line->multicurrency_total_ttc / $factor;
				$newFactor = (float) $newQty * (1 - ((float) $newRemisePercent / 100));
				$fxTargetMc = (float) price2num($pu_ttc_mc * $newFactor, 'MT', 1);
			} else {
				$pu_ttc_mc = $pu_ttc_main * (float) $invoice->multicurrency_tx;
			}
		}

		$vatratecode = $line->tva_tx;
		if (!empty($line->vat_src_code)) {
			$vatratecode .= ' ('.$line->vat_src_code.')';
		}

		$res = $invoice->updateline(
			$line->id,
			$line->desc,
			$pu_ttc_main,
			$newQty,
			$newRemisePercent,
			$line->date_start,
			$line->date_end,
			$vatratecode,
			$line->localtax1_tx,
			$line->localtax2_tx,
			'TTC',
			$line->info_bits,
			$line->product_type,
			$line->fk_parent_line,
			0,
			$line->fk_fournprice,
			$line->pa_ht,
			$line->label,
			$line->special_code,
			$line->array_options,
			$line->situation_percent,
			$line->fk_unit,
			$pu_ttc_mc
		);
		if ($res > 0 && $hasForeign) {
			dol_include_once('/posplus/lib/posplus.lib.php');
			$invoice->fetch($invoice->id);
			foreach ($invoice->lines as $updline) {
				if ((int) $updline->id === (int) $line->id) {
					posplus_sync_line_ttc($this->db, $invoice, $updline, $fxTargetMc);
					break;
				}
			}
		}

		return $res;
	}

	/**
	 * Handle TakePOS line mutations in TTC mode before takepos/invoice.php falls back to HT.
	 * Sets $action = '' when handled here so core does not overwrite the line with HT.
	 *
	 * @param Facture $invoice Draft invoice
	 * @param string  $action  Action name (cleared if handled)
	 * @return void
	 */
	protected function handleTtcLineAction($invoice, &$action)
	{
		global $conf, $langs, $mysoc, $user;

		dol_include_once('/posplus/lib/posplus.lib.php');
		$terminal = posplus_get_terminal();
		if ($terminal !== '' && posplus_get_closed_cashcontrol($this->db, $terminal)) {
			return; // Let core show ACashControlHasBeenclosedForCurrentDay
		}

		$number = (float) GETPOST('number', 'alpha');
		$idline = GETPOSTINT('idline');
		$publicpage = defined('INCLUDE_PHONEPAGE_FROM_PUBLIC_PAGE');

		if ($action == 'addline') {
			if (!getDolGlobalString('TAKEPOS_GROUP_SAME_PRODUCT') || (!$user->hasRight('takepos', 'run') && !$publicpage)) {
				return;
			}
			$idproduct = GETPOSTINT('idproduct');
			if ($idproduct <= 0) {
				return;
			}
			require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
			$prod = new Product($this->db);
			if ($prod->fetch($idproduct) <= 0) {
				return;
			}
			if (isModEnabled('productbatch') && isModEnabled('stock') && $prod->status_batch > 0 && GETPOST('batch', 'alpha') == '') {
				return; // Let core render batch selector
			}
			$qty = GETPOSTISSET('qty') ? GETPOSTFLOAT('qty', '', GETPOSTINT('qty_std') ? 1 : 2) : 1;
			foreach ($invoice->lines as $line) {
				if ($line->product_ref == $prod->ref && $line->special_code != 4) {
					if (getDolGlobalString('TAKEPOS_QTY_IN_STOCK') && (($line->qty + $qty) > $prod->stock_reel)) {
						$invoice->error = $langs->trans("ErrorStockIsNotEnough");
						dol_htmloutput_errors($invoice->error, $invoice->errors, 1);
						$action = '';
						return;
					}
					$result = $this->updateLineFromTtc($invoice, $line, $line->qty + $qty, $line->remise_percent);
					if ($result < 0) {
						dol_htmloutput_errors($invoice->error, $invoice->errors, 1);
					}
					$invoice->fetch($invoice->id);
					$action = '';
					return;
				}
			}
			return; // No matching line: core will run addline + completeTakePosAddLine
		}

		if (empty($invoice->lines)) {
			$invoice->fetch_lines();
		}

		if ($action == 'updateqty') {
			if (!$user->hasRight('takepos', 'editlines') && !$publicpage) {
				return;
			}
			foreach ($invoice->lines as $line) {
				if ($line->id == $idline) {
					$perm = ($user->hasRight('takepos', 'editlines') && ($user->hasRight('takepos', 'editorderedlines') || $line->special_code != "4"));
					if ($publicpage && $invoice->status == $invoice::STATUS_DRAFT && $invoice->pos_source && $invoice->module_source == 'takepos') {
						$perm = true;
					}
					if (!$perm) {
						return;
					}
					$res = $this->updateLineFromTtc($invoice, $line, $number, $line->remise_percent);
					if ($res < 0) {
						dol_htmloutput_errors($invoice->error, $invoice->errors, 1);
					}
					$invoice->fetch($invoice->id);
					$action = '';
					return;
				}
			}
		} elseif ($action == 'updatereduction') {
			if (!$user->hasRight('takepos', 'editlines') && !$publicpage) {
				return;
			}
			require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
			require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
			$customer = new Societe($this->db);
			$customer->fetch((int) $invoice->socid);
			$usercanignoremin = ((getDolGlobalString('MAIN_USE_ADVANCED_PERMS') && !$user->hasRight('produit', 'ignore_price_min_advance')) || !getDolGlobalString('MAIN_USE_ADVANCED_PERMS'));

			foreach ($invoice->lines as $line) {
				if ($line->id == $idline) {
					$price_min = 0;
					if (!empty($line->fk_product)) {
						$prod = new Product($this->db);
						if ($prod->fetch((int) $line->fk_product) > 0) {
							$dataprice = $prod->getSellPrice($mysoc, $customer, 0);
							$price_min = $dataprice['price_min'];
						}
					}
					if ($usercanignoremin && !empty($price_min) && ((float) price2num($line->subprice) * (1 - (float) price2num($number) / 100) < (float) price2num($price_min))) {
						$langs->load("products");
						dol_htmloutput_errors($langs->trans("CantBeLessThanMinPrice", price(price2num($price_min, 'MU'), 0, $langs, 0, 0, -1, $conf->currency)));
					} else {
						$perm = ($user->hasRight('takepos', 'editlines') && ($user->hasRight('takepos', 'editorderedlines') || $line->special_code != "4"));
						if ($publicpage && $invoice->status == $invoice::STATUS_DRAFT && $invoice->pos_source && $invoice->module_source == 'takepos') {
							$perm = true;
						}
						if (!$perm) {
							return;
						}
						$res = $this->updateLineFromTtc($invoice, $line, $line->qty, $number);
						if ($res < 0) {
							dol_htmloutput_errors($invoice->error, $invoice->errors, 1);
						}
					}
					$invoice->fetch($invoice->id);
					$action = '';
					return;
				}
			}
		} elseif ($action == 'update_reduction_global') {
			if (!$user->hasRight('takepos', 'editlines')) {
				return;
			}
			foreach ($invoice->lines as $line) {
				if (!empty($line->fk_remise_except)) {
					continue;
				}
				$res = $this->updateLineFromTtc($invoice, $line, $line->qty, $number);
				if ($res < 0) {
					dol_htmloutput_errors($invoice->error, $invoice->errors, 1);
				}
			}
			$invoice->fetch($invoice->id);
			$action = '';
		}
	}

	/**
	 * TakeposReceipt. Called on the TakePOS receipt page (context "takeposfrontend",
	 * hook TakeposReceipt). The ticket is always rendered here, with the layout of a
	 * fiscal receipt for an 80 mm printer:
	 *  - header with the company tax id, name and address; customer (tax id, name, town,
	 *    phone), operator, cash desk and sale condition (cash / credit);
	 *  - invoice number, date and hour (hour of the operator, not of the hosting);
	 *  - lines "qty x unit price" + description with the tax mark (E)/(G)/(R) and the
	 *    amount without tax; subtotal, tax breakdown (exempt, base and tax per rate),
	 *    payments in the currency of the box/account where they went, and total;
	 *  - all the data coming from users is escaped.
	 *
	 * @param array<string,mixed> $parameters Hook metadata
	 * @param CommonObject        $object    The invoice object
	 * @param string              $action    Current action (if set)
	 * @param HookManager         $hookmanager Hook manager
	 * @return int <0 on error, 0 on success
	 */
	public function TakeposReceipt($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $langs, $conf, $mysoc, $nojs, $user;

		$this->resprints = '';

		if (!is_object($object) || empty($object->element) || $object->element != 'facture') {
			return 0;
		}

		dol_include_once('/posplus/lib/posplus.lib.php');
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$langs->loadLangs(array("main", "bills", "cashdesk", "companies", "posplus@posplus"));

		$isspecimen = (GETPOST('specimen') || !empty($object->specimen) || empty($object->id));
		$facid = ($isspecimen ? 0 : (int) $object->id);
		$gift = GETPOSTINT('gift');
		$showamounts = ($gift != 1);
		$terminal = (empty($_SESSION['takeposterminal']) ? '' : $_SESSION['takeposterminal']);

		// Currency of the amounts: the invoice currency when it is a foreign one (e.g. Bs),
		// otherwise the main currency.
		$cur = $conf->currency;
		$usemc = (isModEnabled('multicurrency') && !empty($object->multicurrency_code) && $object->multicurrency_code != $conf->currency && (float) $object->multicurrency_tx > 0);
		if ($usemc) {
			$cur = $object->multicurrency_code;
		}
		$amt = function ($main, $foreign) use ($usemc) {
			return ($usemc ? (float) $foreign : (float) $main);
		};
		$money = function ($amount) use ($cur) {
			return posplus_ticket_amount($amount, $cur);
		};
		// Row "label ........ value"
		$row = function ($left, $right = '', $class = '') {
			return '<tr'.($class ? ' class="'.$class.'"' : '').'><td class="l">'.$left.'</td><td class="r">'.$right.'</td></tr>';
		};

		$out = '<style>
.tk { font-family: "Courier New", Courier, monospace; font-size: 12px; line-height: 1.3; color: #000; max-width: 76mm; margin: 0 auto; }
.tk .c { text-align: center; }
.tk table { width: 100%; border-collapse: collapse; }
.tk td { padding: 0; vertical-align: top; }
.tk td.l { text-align: left; }
.tk td.r { text-align: right; white-space: nowrap; padding-left: 6px; }
.tk tr.sep td, .tk .sep { border-top: 1px dashed #000; padding-top: 2px; }
.tk tr.total td { font-weight: bold; font-size: 1.15em; }
.tk .title { font-weight: bold; margin-top: 4px; }
.tk .small { font-size: 0.9em; }
.tk .upper { text-transform: uppercase; }
.tk.tkbold, .tk.tkbold * { font-weight: bold; }
</style>';
		// Option POSPLUS_TICKET_BOLD: the whole ticket in bold (darker print on thermal printers)
		$out .= '<div class="tk'.(getDolGlobalInt('POSPLUS_TICKET_BOLD') ? ' tkbold' : '').'">';

		// ---- Company header ----
		$companyid = ($mysoc->tva_intra ? $mysoc->tva_intra : $mysoc->idprof1);
		$out .= '<div class="c"><br>';
		if ($companyid) {
			$out .= dol_escape_htmltag($companyid).'<br>';
		}
		$out .= '<b class="upper">'.dol_escape_htmltag($mysoc->name).'</b><br>';
		if ($mysoc->address) {
			$out .= nl2br(dol_escape_htmltag($mysoc->address)).'<br>';
		}
		$townstate = trim($mysoc->town.($mysoc->state ? ' - '.$mysoc->state : ''), ' -');
		if ($townstate) {
			$out .= dol_escape_htmltag($townstate).'<br>';
		}
		if ($isspecimen) {
			$out .= '!!! SPECIMEN !!!<br>';
		}
		$out .= '</div>';

		// Header free text (setup of the admin, HTML allowed as in the core)
		$constFreeText = 'TAKEPOS_HEADER'.(empty($terminal) ? '0' : $terminal);
		if (getDolGlobalString('TAKEPOS_HEADER') || getDolGlobalString($constFreeText)) {
			$newfreetext = '';
			$substitutionarray = getCommonSubstitutionArray($langs);
			complete_substitutions_array($substitutionarray, $langs, $object);
			if (getDolGlobalString('TAKEPOS_HEADER')) {
				$newfreetext .= make_substitutions(getDolGlobalString('TAKEPOS_HEADER'), $substitutionarray);
			}
			if (getDolGlobalString($constFreeText)) {
				$newfreetext .= make_substitutions(getDolGlobalString($constFreeText), $substitutionarray);
			}
			$out .= '<div class="c">'.nl2br($newfreetext).'</div>';
		}

		// ---- Customer, operator, cash desk, sale condition ----
		$out .= '<div>';
		$genericid = getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$terminal);
		$soc = new Societe($db);
		if (!$isspecimen && $object->socid > 0 && $object->socid != $genericid && $soc->fetch($object->socid) > 0) {
			$socid = ($soc->tva_intra ? $soc->tva_intra : $soc->idprof1);
			if ($socid) {
				$out .= $langs->trans('PosplusTicketCustomerId').': '.dol_escape_htmltag($socid).'<br>';
			}
			$out .= $langs->trans('PosplusTicketCustomerName').': '.dol_escape_htmltag($soc->name).'<br>';
			// Shipping address (option of the setup): the shipping contact of the invoice
			// when there is one, otherwise the address of the customer.
			$shipcontact = null;
			if (getDolGlobalString('POSPLUS_TICKET_SHIPPING_ADDRESS')) {
				$shipids = $object->getIdContact('external', 'SHIPPING');
				if (!empty($shipids)) {
					require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
					$tmpcontact = new Contact($db);
					if ($tmpcontact->fetch((int) reset($shipids)) > 0) {
						$shipcontact = $tmpcontact;
					}
				}
				$addrsrc = ($shipcontact && ($shipcontact->address || $shipcontact->town) ? $shipcontact : $soc);
				$shiptown = trim(trim($addrsrc->zip.' '.$addrsrc->town).($addrsrc->state ? ' - '.$addrsrc->state : ''), ' -');
				if ($addrsrc->address || $shiptown) {
					$out .= $langs->trans('PosplusTicketShippingAddress').':<br>';
					if ($shipcontact && $addrsrc === $shipcontact) {
						$out .= dol_escape_htmltag($shipcontact->getFullName($langs)).'<br>';
					}
					if ($addrsrc->address) {
						$out .= '<span class="upper">'.nl2br(dol_escape_htmltag($addrsrc->address)).'</span><br>';
					}
					if ($shiptown) {
						$out .= '<span class="upper">'.dol_escape_htmltag($shiptown).'</span><br>';
					}
				}
			} elseif ($soc->town) {
				$out .= '<span class="upper">'.dol_escape_htmltag($soc->town).'</span><br>';
			}
		} else {
			$soc = null;
			$shipcontact = null;
		}
		$operator = '';
		$authorid = (!empty($object->user_creation_id) ? (int) $object->user_creation_id : (int) $user->id);
		if ($authorid > 0) {
			$tmpuser = new User($db);
			if ($tmpuser->fetch($authorid) > 0) {
				$operator = $tmpuser->login;
			}
		}
		$phoneandop = '';
		// Phones of the customer (and of the shipping contact), unless hidden in the setup
		if ($soc && !getDolGlobalString('POSPLUS_TICKET_HIDE_PHONES')) {
			$phones = array($soc->phone, $soc->phone_mobile);
			if ($shipcontact) {
				$phones = array_merge($phones, array($shipcontact->phone_pro, $shipcontact->phone_mobile));
			}
			$phones = array_unique(array_filter(array_map('trim', array_map('strval', $phones))));
			if ($phones) {
				$phoneandop .= $langs->trans('PosplusTicketPhone').': '.dol_escape_htmltag(implode(' / ', $phones)).' ';
			}
		}
		if ($operator) {
			$phoneandop .= $langs->trans('PosplusTicketOperator').': '.dol_escape_htmltag($operator);
		}
		if ($phoneandop) {
			$out .= $phoneandop.'<br>';
		}
		$out .= $langs->trans('PosplusTicketCashDesk').': '.($isspecimen ? '99' : dol_escape_htmltag($object->pos_source ? $object->pos_source : 'Backoffice')).'<br>';
		$remain = ($isspecimen ? 0 : (float) price2num($object->getRemainToPay(), 'MT'));
		$out .= '<span class="upper">'.$langs->trans($remain > 0 && $object->status != $object::STATUS_DRAFT ? 'PosplusTicketCreditSale' : 'PosplusTicketCashSale').'</span>';
		$out .= '</div>';

		// ---- Document title, number, date and hour ----
		// Name of the document: the one configured in TakePOS (TAKEPOS_RECEIPT_NAME, e.g.
		// "NOTA DE DESPACHO"), printed once, with the number.
		$docname = (getDolGlobalString('TAKEPOS_RECEIPT_NAME') ? dol_escape_htmltag(getDolGlobalString('TAKEPOS_RECEIPT_NAME')) : $langs->trans('PosplusTicketInvoice'));
		$out .= '<table class="title">';
		$out .= $row('<span class="upper">'.$docname.':</span>', ($isspecimen ? '99999' : dol_escape_htmltag($object->ref)));
		// Date of the invoice: calendar day stored by the core (DATE column), printed as is.
		// Hour of the sale: time of the last payment (date_valid is a DATE column, without
		// hour), else creation time of the invoice; in the timezone of the operator.
		$datetxt = ($object->date ? dol_print_date($object->date, '%d-%m-%Y', 'tzserver') : posplus_print_date(dol_now(), '%d-%m-%Y'));
		$saletime = 0;
		if ($facid) {
			$resql = $db->query("SELECT MAX(p.datep) as datep FROM ".MAIN_DB_PREFIX."paiement_facture as pf JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement WHERE pf.fk_facture = ".((int) $facid));
			if ($resql && ($obj = $db->fetch_object($resql)) && !empty($obj->datep)) {
				$saletime = $db->jdate($obj->datep);
			}
		}
		if (empty($saletime)) {
			$saletime = (!empty($object->date_creation) ? $object->date_creation : dol_now());
		}
		$hourtxt = posplus_print_date($saletime, '%I:%M %p');
		$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketDate').'</span>: '.$datetxt, '<span class="upper">'.$langs->trans('PosplusTicketHour').'</span>: '.$hourtxt);
		$out .= '</table>';

		// Print counter (the core does it after the hook, so it must be done here)
		if (!$isspecimen && $object->status == $object::STATUS_CLOSED) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."facture SET pos_print_counter = pos_print_counter + 1";
			$sql .= " WHERE rowid = ".((int) $object->id);
			$db->query($sql);
			$object->pos_print_counter += 1;
		}
		if ($object->status == $object::STATUS_DRAFT) {
			$out .= '<div class="c"><b>*** '.strtoupper($langs->trans("TemporaryReceipt")).' ***</b></div>';
		} elseif ($object->pos_print_counter >= 2) {
			$out .= '<div class="c"><b>*** '.$langs->transnoentities("DUPLICATA");
			if (getDolGlobalString('TAKEPOS_SHOW_PRINT_COUNTER_ON_RECEIPT')) {
				$out .= ' (no '.((int) $object->pos_print_counter - 1).')';
			}
			$out .= ' ***</b><br>'.$langs->trans('DateOfPrinting').': '.posplus_print_date(dol_now(), '%d-%m-%Y %I:%M %p').'</div>';
		}

		// ---- Tax marks: E exempt, G general (highest rate), R reduced (other rates) ----
		$rates = array();
		foreach ($object->lines as $line) {
			if ((float) $line->tva_tx > 0) {
				$rates[(string) (float) $line->tva_tx] = (float) $line->tva_tx;
			}
		}
		arsort($rates);
		$taxmark = array('0' => 'E');
		$first = true;
		foreach ($rates as $key => $rate) {
			$taxmark[$key] = ($first ? 'G' : 'R');
			$first = false;
		}

		// ---- Lines ----
		$out .= '<table>';
		$firstline = true;
		if ($action == 'without_details') {
			$qty = GETPOSTINT('qty') > 0 ? GETPOSTINT('qty') : 1;
			$out .= $row($qty.'x '.dol_escape_htmltag(GETPOST('label', 'alphanohtml')), ($showamounts ? $money($amt($object->total_ht, $object->multicurrency_total_ht)) : ''), 'sep');
		} else {
			foreach ($object->lines as $line) {
				$desc = (!empty($line->product_label) ? $line->product_label : $line->desc);
				$desc = dol_escape_htmltag(dol_string_nohtmltag((string) $desc));
				$mark = (isset($taxmark[(string) (float) $line->tva_tx]) ? $taxmark[(string) (float) $line->tva_tx] : 'G');
				$qtyline = price2num($line->qty, 'MS').'x';
				if ($showamounts) {
					$qtyline .= ' '.$money($amt($line->subprice, $line->multicurrency_subprice));
				}
				$out .= $row($qtyline, '', ($firstline ? 'sep' : ''));
				if ($showamounts && (float) $line->remise_percent > 0) {
					$out .= $row($langs->trans('PosplusTicketDiscount').' '.price2num($line->remise_percent, 'MU').'%');
				}
				$out .= $row('<span class="upper">'.$desc.'</span> ('.$mark.')', ($showamounts ? $money($amt($line->total_ht, $line->multicurrency_total_ht)) : ''));
				$firstline = false;
			}
		}

		if ($showamounts) {
			// ---- Subtotal and tax breakdown ----
			$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketSubtotal').'</span>', $money($amt($object->total_ht, $object->multicurrency_total_ht)), 'sep');
			$bases = array();
			$taxes = array();
			foreach ($object->lines as $line) {
				$key = (string) (float) $line->tva_tx;
				$bases[$key] = (isset($bases[$key]) ? $bases[$key] : 0) + $amt($line->total_ht, $line->multicurrency_total_ht);
				$taxes[$key] = (isset($taxes[$key]) ? $taxes[$key] : 0) + $amt($line->total_tva, $line->multicurrency_total_tva);
			}
			ksort($bases, SORT_NUMERIC); // Exempt first, then each rate (as a fiscal receipt)
			$firsttax = true;
			foreach ($bases as $key => $base) {
				if ((float) $key == 0) {
					$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketExempt').'</span>', $money($base), ($firsttax ? 'sep' : ''));
				} else {
					$ratetxt = $taxmark[$key].number_format((float) $key, 2, ',', '.').'%';
					$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketBase').'</span> '.$ratetxt, $money($base), ($firsttax ? 'sep' : ''));
					$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketVat').'</span> '.$ratetxt, $money($taxes[$key]));
				}
				$firsttax = false;
			}
			if (price2num($object->total_localtax1, 'MU')) {
				$out .= $row($langs->trans('TotalLT1'), $money($amt($object->total_localtax1, $object->total_localtax1)));
			}
			if (price2num($object->total_localtax2, 'MU')) {
				$out .= $row($langs->trans('TotalLT2'), $money($amt($object->total_localtax2, $object->total_localtax2)));
			}

			// ---- Payments: each one in the currency of the box/account where it went ----
			if ($facid) {
				$sql = "SELECT p.pos_change as pos_change, p.num_paiement as num_payment, pf.amount as amount, pf.multicurrency_amount, f.multicurrency_code,";
				$sql .= " cp.code, cp.libelle as label, ba.currency_code as bankcurrency";
				$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
				$sql .= " JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture";
				$sql .= " JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
				$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as cp ON p.fk_paiement = cp.id";
				$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank as b ON b.rowid = p.fk_bank";
				$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON ba.rowid = b.fk_account";
				$sql .= " WHERE pf.fk_facture = ".((int) $facid);
				$sql .= " ORDER BY p.datep, p.rowid";
				$resql = $db->query($sql);
				if ($resql) {
					$firstpay = true;
					while ($obj = $db->fetch_object($resql)) {
						$bankcurrency = (!empty($obj->bankcurrency) ? $obj->bankcurrency : $conf->currency);
						if ($bankcurrency != $conf->currency && $bankcurrency == $obj->multicurrency_code) {
							$payamount = (float) $obj->multicurrency_amount;
							$paycur = $bankcurrency;
						} else {
							$payamount = (float) $obj->amount;
							$paycur = $conf->currency;
						}
						// pos_change: change given back in the main currency (cash LIQ only)
						$haschange = ($obj->pos_change > 0 && $paycur == $conf->currency);
						if ($haschange) {
							$payamount += (float) $obj->pos_change; // Amount received
						}
						$out .= $row(dol_escape_htmltag(posplus_payment_label($obj->code, (string) $obj->label)), posplus_ticket_amount($payamount, $paycur), ($firstpay ? 'sep' : ''));
						if ($haschange) {
							$out .= $row($langs->trans('Change'), posplus_ticket_amount($obj->pos_change, $paycur));
						}
						// Reference of the payment (confirmation number of a transfer, mobile payment...)
						if ((string) $obj->num_payment !== '') {
							$out .= $row($langs->trans('PosplusTicketRef').': '.dol_escape_htmltag($obj->num_payment));
						}
						$firstpay = false;
					}
				}
			}

			// ---- Total ----
			$out .= $row('<span class="upper">'.$langs->trans('PosplusTicketTotal').'</span>', $money($amt($object->total_ttc, $object->multicurrency_total_ttc)), 'sep total');
		}
		$out .= '</table>';

		// Footer free text (setup of the admin)
		$constFreeText = 'TAKEPOS_FOOTER'.(empty($terminal) ? '0' : $terminal);
		if (getDolGlobalString('TAKEPOS_FOOTER') || getDolGlobalString($constFreeText)) {
			$newfreetext = '';
			$substitutionarray = getCommonSubstitutionArray($langs);
			complete_substitutions_array($substitutionarray, $langs, $object);
			if (getDolGlobalString($constFreeText)) {
				$newfreetext .= make_substitutions(getDolGlobalString($constFreeText), $substitutionarray);
			}
			if (getDolGlobalString('TAKEPOS_FOOTER')) {
				$newfreetext .= make_substitutions(getDolGlobalString('TAKEPOS_FOOTER'), $substitutionarray);
			}
			$out .= '<div class="c sep">'.$newfreetext.'</div>';
		}

		$out .= '</div>';
		$out .= "<br>\n<!-- Need a margin to avoid that the print of the ticket is cut by the browser -->";

		// Auto print
		if (!GETPOST('forcenoautoopen') && !$isspecimen && empty($nojs) && $facid) {
			$out .= '<script type="text/javascript">window.print();</script>';
		}

		$out .= '</body></html>';

		$this->resprints = $out;
		return 0;
	}
}
