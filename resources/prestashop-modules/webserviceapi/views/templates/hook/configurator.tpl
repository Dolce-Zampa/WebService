<div class="panel">
  <h3>Configuratore</h3>
  <label for="webserviceapi_configurator_type">Tipo di configuratore</label>
  <select class="form-control" id="webserviceapi_configurator_type" name="webserviceapi_configurator_type">
    <option value="legacy" {if $configurator_type == 'legacy'}selected{/if}>Configuratore esistente</option>
    <option value="necklace" {if $configurator_type == 'necklace'}selected{/if}>Collana con ciondoli</option>
    <option value="made_to_measure_harness" {if $configurator_type == 'made_to_measure_harness'}selected{/if}>Pettorina su misura</option>
  </select>
  <input type="hidden" name="webserviceapi_configurator_active" value="0">
  <label><input type="checkbox" name="webserviceapi_configurator_active" value="1" {if $configurator_active}checked{/if}> Configuratore attivo</label>
  <label for="webserviceapi_configurator_json">Configurazione JSON</label>
  <textarea class="form-control" id="webserviceapi_configurator_json" name="webserviceapi_configurator_json" rows="16">{$configurator_json|escape:'html':'UTF-8'}</textarea>
  <p class="help-block">Per la collana configura charms (id, label, image e promotionalPriceEur facoltativo), tagShapes, letteringTypes, nameMaxLength (predefinito 20) e combinations per 0, 2, 4 e 6 ciondoli, con impatto prezzo zero.</p>
  <p class="help-block">Per la pettorina configura colors (array di valori esadecimali), guideImageUrl, unit, measurements (neck, torso, chest, length con min, max e step) e pricing. I valori di tariffa e misura devono provenire dalla specifica approvata.</p>
</div>
