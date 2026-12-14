<fieldset class="customer-fields">
    <legend>Customer (optional)</legend>
    <p><small>Never needed to order or pay. The tick below is off unless the customer says yes.</small></p>
    <label>Name <input name="customer_name" maxlength="80" autocomplete="off"></label>
    <label>Phone <input name="customer_phone" maxlength="25" inputmode="tel" autocomplete="off"></label>
    <label class="option"><input type="checkbox" name="marketing_consent" value="1"> {{ \App\Domain\Crm\Customers::consentText(auth('staff')->user()->restaurant_id) }}</label>
</fieldset>
