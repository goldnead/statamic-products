<script setup>
/**
 * Die Felder eines Produkts, einmal, fuer beide Seiten, die sie zeigen.
 *
 * Die Detailseite IST das Formular (wie beim Collection-Entry), und das Anlegen
 * laeuft ueber dieselben Felder. Zwei Abschriften derselben Liste liefen
 * auseinander, sobald ein Feld dazukommt.
 *
 * Geruest wie beim Entry: Tabs ueber der ganzen Breite, darunter links der
 * Inhalt des Tabs, rechts eine Seitenspalte, die bei jedem Tab stehen bleibt.
 * In die Seitenspalte kommt, was man beim Bearbeiten immer sehen will: der
 * Schalter und die Kennung. Jede Karte ist `Panel > Card`, so baut core seine
 * Abschnitte (`Publish/Sections.vue`): das Panel ist der graue Rahmen, die Karte
 * die weisse Flaeche darin.
 *
 * Core baut Tabs und Seitenspalte aus einem Blueprint (`PublishTabs`). Dieses
 * Formular hat keinen, weil seine Felder von Hand verdrahtet sind; die
 * Bauteile sind dieselben, das Gitter (`1fr` und 20rem, Abstand 8) auch.
 *
 * Der vierte Tab, „Angebote und Kaeufer", gehoert der Detailseite: wer sie
 * fuellt, gibt ihn ueber den Slot `related`. Beim Anlegen gibt es ihn nicht.
 *
 * `form` wird direkt bearbeitet, statt ueber zwanzig `v-model`-Leitungen.
 */
import { SortableList } from '@statamic/cms';
import { variantRows } from './optionTags.js';
import OptionRow from './OptionRow.vue';
import { computed, ref, useSlots, watch } from 'vue';
import {
    Alert, Button, CardPanel, Combobox, Field, Input, Select, Switch, Textarea,
    Table, TableCell, TableColumn, TableColumns, TableRow, TableRows,
    TabContent, TabList, TabTrigger, Tabs,
} from '@statamic/cms/ui';

const props = defineProps({
    form: { type: Object, required: true },
    errors: { type: Object, default: () => ({}) },
    // currency, configuredHandles, types
    context: { type: Object, required: true },
    // sold, ref_missing, shadowed, values — nur beim bestehenden Produkt
    product: { type: Object, default: null },
    t: { type: Object, required: true },
});

const slots = useSlots();
const hasRelated = computed(() => Boolean(slots.related));

const tab = ref('basics');

// Welcher Tab welches Feld traegt. Ein Fehler in einem verdeckten Tab waere
// unsichtbar, also springt die Seite zum ersten Tab mit einem Fehler.
const tabOfField = {
    tax_class: 'basics',
    price_bound: 'basics',
    gpsr_manufacturer: 'basics',
    gpsr_address: 'basics',
    gpsr_email: 'basics',
    stock: 'basics',
    gpsr_outside_eu: 'basics',
    gpsr_eu_responsible: 'basics',
    gpsr_safety_instructions: 'basics',
    options: 'basics', variants: 'basics', sku: 'basics',
    name: 'basics', type: 'basics', ref: 'basics',
    amount_cent: 'price', currency: 'price', interval: 'price', times: 'price',
    trial_days: 'price', trial_amount_cent: 'price',
    digital: 'supply', grants: 'supply',
};

watch(() => props.errors, (errors) => {
    const hit = Object.keys(errors || {}).map((key) => tabOfField[key.split('.')[0]]).find(Boolean);

    if (hit) tab.value = hit;
});

/**
 * Strings, not booleans: `Select` declares its `modelValue` as Object, Number or
 * String, and a boolean option silently never selects. Laravel's `boolean` rule
 * reads '1' and '0' alike, and '0' still counts as *present* for `required`.
 */
const supplyOptions = computed(() => [
    { value: '1', label: props.t.digital_yes },
    { value: '0', label: props.t.digital_no },
]);

const shadowed = computed(() => props.form.handle !== ''
    && props.context.configuredHandles.includes(props.form.handle));

const chosenType = computed(() => props.context.types.find((type) => type.value === props.form.type) || null);

// A download's thing *is* the product, so it points at nothing.
const needsRef = computed(() => Boolean(chosenType.value?.needs_ref));

const refMissing = computed(() => Boolean(props.product?.ref_missing) && props.form.ref === props.product.values.ref);

const handleFrozen = computed(() => Boolean(props.product?.sold));

// Die Zugaenge dieser Marke, dazu jeder Slug, der schon am Produkt steht und
// keinen Zugang hat (Bestand). Ohne die zweite Haelfte zeigte der Picker einen
// gespeicherten Slug als leere Pille. Gespeichert wird in beiden Faellen der Slug.
const accessOptions = computed(() => (props.context.accesses || []).map((access) => ({
    value: access.value,
    label: `${access.label} (${access.value})`,
})));

const knownSlugs = computed(() => new Set((props.context.accesses || []).map((access) => access.value)));

const unresolvedGrants = computed(() => (props.form.grants || []).filter((slug) => !knownSlugs.value.has(slug)));

// Fuehrt ein freigeschalteter Zugang die Inhalte, ist der Verweis optional; der
// Server prueft dasselbe.
const grantsAnAccess = computed(() => (props.form.grants || []).some((slug) => knownSlugs.value.has(slug)));

const grantOptions = computed(() => [
    ...accessOptions.value,
    ...unresolvedGrants.value.map((slug) => ({ value: slug, label: slug })),
]);

// A new form after saving also brings new originals. Remount its rows, but
// keep each row mounted when the user changes the order or name.
const optionKeys = new WeakMap();
let nextKey = 0;
function optionKey(option) {
    if (!optionKeys.has(option)) optionKeys.set(option, nextKey++);
    return optionKeys.get(option);
}

const rows = computed(() => variantRows(props.form.variants, props.form.options));

function numberOrNull(key, value, target = props.form) {
    target[key] = value === '' || value === null ? null : Number(value);
}
</script>

<template>
    <Tabs v-model="tab">
        <!-- Vier Tabs sind auf 390px breiter als die Zeile. Statt in drei Zeilen
             umzubrechen, scrollt die Leiste waagerecht. -->
        <TabList class="overflow-x-auto overflow-y-hidden">
            <TabTrigger name="basics" :text="t.section_basics" class="whitespace-nowrap" />
            <TabTrigger name="price" :text="t.section_price" class="whitespace-nowrap" />
            <TabTrigger name="supply" :text="t.section_supply" class="whitespace-nowrap" />
            <TabTrigger v-if="hasRelated" name="related" :text="t.show_action" class="whitespace-nowrap" />
        </TabList>

        <!-- Das Gitter von `Publish/Tabs.vue`: Inhalt und Seitenspalte, Abstand 8.
             Unter 1024px liegt die Seitenspalte unter dem Inhalt, wie beim Entry. -->
        <div class="mt-4 grid max-w-[1180px] items-start gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0">
                <div v-if="shadowed || refMissing" class="mb-4 space-y-4">
                    <Alert v-if="shadowed" variant="warning" :text="t.shadowed_warning" />
                    <Alert v-if="refMissing" variant="error" :text="t.ref_missing_warning" />
                </div>

                <TabContent name="basics">
                    <CardPanel>
                        <div class="space-y-5">
                                <Field :label="t.field_name" :instructions="t.field_name_help" :error="errors.name" required>
                                    <Input v-model="form.name" />
                                </Field>

                                <div>
                                    <Field :label="t.field_type" :instructions="t.field_type_help" :error="errors.type" required>
                                        <Select v-model="form.type" :options="context.types" />
                                    </Field>

                                    <p v-if="chosenType" class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                        {{ chosenType.description }}
                                    </p>
                                </div>

                                <template v-if="form.type === 'physical' || (form.type && !form.interval?.trim())">
                                    <Field :label="t.tax_class" :error="errors.tax_class">
                                        <Input v-model="form.tax_class" />
                                    </Field>
                                    <Field :label="t.price_bound" :error="errors.price_bound">
                                        <Switch v-model="form.price_bound" />
                                    </Field>
                                </template>

                                <template v-if="form.type === 'physical'">
                                    <Field v-if="!form.options.length" :label="t.stock" :error="errors.stock">
                                        <Input :model-value="form.stock" type="number" min="0" @update:model-value="numberOrNull('stock', $event)" />
                                    </Field>
                                    <Field :label="t.gpsr_manufacturer" :error="errors.gpsr_manufacturer" required>
                                        <Input v-model="form.gpsr_manufacturer" />
                                    </Field>
                                    <Field :label="t.gpsr_address" :error="errors.gpsr_address" required>
                                        <Textarea v-model="form.gpsr_address" />
                                    </Field>
                                    <Field :label="t.gpsr_email" :error="errors.gpsr_email" required>
                                        <Input v-model="form.gpsr_email" />
                                    </Field>
                                    <Field :label="t.gpsr_outside_eu" :error="errors.gpsr_outside_eu">
                                        <Switch v-model="form.gpsr_outside_eu" />
                                    </Field>
                                    <Field v-if="form.gpsr_outside_eu" :label="t.gpsr_eu_responsible" :error="errors.gpsr_eu_responsible" required>
                                        <Textarea v-model="form.gpsr_eu_responsible" />
                                    </Field>
                                    <Field :label="t.gpsr_safety_instructions" :error="errors.gpsr_safety_instructions">
                                        <Textarea v-model="form.gpsr_safety_instructions" />
                                    </Field>
                                </template>

                                <div class="space-y-4">
                                    <template v-if="form.options.length">
                                        <p class="text-sm">{{ t.option_help }}</p>
                                        <SortableList v-model="form.options" item-class="product-option" handle-class="option-handle" vertical :distance="5" :mirror="false">
                                            <div class="space-y-3">
                                                <OptionRow
                                                    v-for="(option, i) in form.options" :key="optionKey(option)"
                                                    class="product-option" :option="option" :t="t"
                                                    @remove="form.options.splice(i, 1)"
                                                />
                                            </div>
                                        </SortableList>
                                    </template>
                                    <Button :text="t.add_option" @click="form.options.push({ name: '', values: [], original_name: null, originals: [] })" />
                                    <Alert v-for="key in Object.keys(errors).filter(k => /^(options|variants|sku)(\.|$)/.test(k))" :key="key" variant="error" :text="errors[key]" />
                                    <div v-if="form.variants.length || product?.retired_variants?.length" class="overflow-x-auto">
                                        <Table>
                                            <TableColumns>
                                                <TableColumn class="min-w-32 whitespace-normal! break-words">{{ t.combination }}</TableColumn>
                                                <TableColumn>{{ t.sku }}</TableColumn>
                                                <TableColumn>{{ t.variant_price }}</TableColumn>
                                                <TableColumn>{{ t.stock }}</TableColumn>
                                                <TableColumn>{{ t.stock_threshold }}</TableColumn>
                                                <TableColumn>{{ t.variant_active }}</TableColumn>
                                            </TableColumns>
                                            <TableRows>
                                                <TableRow v-for="{ variant, label } in rows" :key="variant.id">
                                                    <TableCell class="min-w-32 whitespace-normal! break-words">{{ label }}</TableCell>
                                                    <TableCell class="min-w-40">
                                                        <label class="sr-only" :for="'variant-sku-' + variant.id">{{ label }} · {{ t.sku }}</label>
                                                        <Input v-model="variant.sku" size="sm" :disabled="variant.sold" :id="'variant-sku-' + variant.id" />
                                                    </TableCell>
                                                    <TableCell class="w-40 min-w-36">
                                                        <label class="sr-only" :for="'variant-price-' + variant.id">{{ label }} · {{ t.variant_price }}</label>
                                                        <Input
                                                            :model-value="variant.amount_cent" size="sm" type="number" min="0"
                                                            :id="'variant-price-' + variant.id"
                                                            :append="form.currency || context.currency"
                                                            @update:model-value="numberOrNull('amount_cent', $event, variant)"
                                                        />
                                                    </TableCell>
                                                    <TableCell class="w-20 min-w-20">
                                                        <label class="sr-only" :for="'variant-stock-' + variant.id">{{ label }} · {{ t.stock }}</label>
                                                        <Input :model-value="variant.stock" size="sm" type="number" min="0" :id="'variant-stock-' + variant.id" @update:model-value="numberOrNull('stock', $event, variant)" />
                                                    </TableCell>
                                                    <TableCell class="w-24 min-w-24">
                                                        <label class="sr-only" :for="'variant-threshold-' + variant.id">{{ label }} · {{ t.stock_threshold }}</label>
                                                        <Input :model-value="variant.stock_threshold" size="sm" type="number" min="0" :id="'variant-threshold-' + variant.id" @update:model-value="numberOrNull('stock_threshold', $event, variant)" />
                                                    </TableCell>
                                                    <TableCell>
                                                        <label class="sr-only" :for="'variant-active-' + variant.id">{{ label }} · {{ t.variant_active }}</label>
                                                        <Switch v-model="variant.active" size="sm" :id="'variant-active-' + variant.id" />
                                                    </TableCell>
                                                </TableRow>
                                                <TableRow v-for="variant in product?.retired_variants" :key="variant.id" class="text-gray-500 dark:text-gray-400">
                                                    <TableCell>{{ variant.label }}</TableCell>
                                                    <TableCell>{{ variant.sku }}</TableCell>
                                                    <TableCell colspan="4">{{ t.variant_retired }}</TableCell>
                                                </TableRow>
                                            </TableRows>
                                        </Table>
                                        <p v-if="form.variants.length" class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ t.variant_help }}</p>
                                    </div>
                                </div>

                                <Field
                                    v-if="needsRef"
                                    :label="chosenType.ref_label"
                                    :instructions="t.field_ref_help"
                                    :error="errors.ref"
                                    :required="!grantsAnAccess"
                                >
                                    <Input v-model="form.ref" class="font-mono text-xs" />
                                </Field>
                        </div>
                    </CardPanel>
                </TabContent>

                <TabContent name="price">
                    <CardPanel>
                        <div class="space-y-5">
                                <div>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <Field :label="t.field_amount" :error="errors.amount_cent" required>
                                            <Input
                                                :model-value="form.amount_cent"
                                                type="number"
                                                min="0"
                                                :append="form.currency || context.currency"
                                                @update:model-value="numberOrNull('amount_cent', $event)"
                                            />
                                        </Field>

                                        <Field :label="t.field_currency" :error="errors.currency">
                                            <Input v-model="form.currency" class="font-mono uppercase" :placeholder="context.currency" />
                                        </Field>
                                    </div>

                                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                        {{ t.field_amount_help }} {{ t.field_currency_help }}
                                    </p>
                                </div>

                                <!-- Vier Felder, eine Entscheidung: der Hilfstext steht
                                     einmal darunter. Leer ist der Normalfall (einmalig
                                     zahlen); ohne Rhythmus sind die drei anderen
                                     wirkungslos und werden beim Speichern mit geleert. -->
                                <div>
                                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <Field :label="t.field_interval" :error="errors.interval">
                                            <Input v-model="form.interval" class="font-mono" :placeholder="t.field_interval_placeholder" />
                                        </Field>

                                        <Field :label="t.field_times" :error="errors.times">
                                            <Input
                                                :model-value="form.times"
                                                type="number"
                                                min="1"
                                                :placeholder="t.field_times_placeholder"
                                                :disabled="!form.interval"
                                                @update:model-value="numberOrNull('times', $event)"
                                            />
                                        </Field>

                                        <Field :label="t.field_trial_days" :error="errors.trial_days">
                                            <Input
                                                :model-value="form.trial_days"
                                                type="number"
                                                min="0"
                                                :disabled="!form.interval"
                                                @update:model-value="numberOrNull('trial_days', $event)"
                                            />
                                        </Field>

                                        <Field :label="t.field_trial_amount" :error="errors.trial_amount_cent">
                                            <Input
                                                :model-value="form.trial_amount_cent"
                                                type="number"
                                                min="0"
                                                :append="form.currency || context.currency"
                                                :disabled="!form.interval"
                                                @update:model-value="numberOrNull('trial_amount_cent', $event)"
                                            />
                                        </Field>
                                    </div>

                                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ t.field_plan_help }}</p>
                                </div>
                        </div>
                    </CardPanel>
                </TabContent>

                <TabContent name="supply">
                    <CardPanel>
                        <div class="space-y-5">
                                <!-- Keine Vorauswahl, und der leere Zustand ist der
                                     Punkt: eine Steuerangabe, die ein Default fuer
                                     jemanden beantwortete. -->
                                <Field v-if="form.type !== 'physical'" :label="t.field_digital" :instructions="t.field_digital_help" :error="errors.digital" required>
                                    <Select v-model="form.digital" :options="supplyOptions" />
                                </Field>

                                <Field :label="t.field_grants" :instructions="t.field_grants_help" :error="errors.grants">
                                    <!-- Ein Picker ueber die Zugaenge. `taggable` bleibt:
                                         bis zur Uebernahme fuehrt die Website manche Zugaenge
                                         noch selbst, und deren Slug muss sich weiter
                                         eintippen lassen. `searchable` ist daneben Pflicht. -->
                                    <Combobox
                                        v-model="form.grants"
                                        :options="grantOptions"
                                        :placeholder="t.field_grants_placeholder"
                                        multiple
                                        searchable
                                        taggable
                                        clearable
                                    />
                                    <!-- Kein Fehler, nur eine Auskunft: vergeben wird der
                                         Slug trotzdem. -->
                                    <p v-if="unresolvedGrants.length" class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                        {{ t.grants_unresolved.replace(':slugs', unresolvedGrants.join(', ')) }}
                                    </p>
                                </Field>
                        </div>
                    </CardPanel>
                </TabContent>

                <TabContent v-if="hasRelated" name="related">
                    <slot name="related" />
                </TabContent>
            </div>

            <!-- Die Seitenspalte wie beim Entry, bei jedem Tab sichtbar. -->
            <div class="space-y-4">
                <CardPanel>
                    <div class="space-y-5">
                        <Field :label="t.field_active" :instructions="t.field_active_help" :error="errors.active">
                            <Switch v-model="form.active" />
                        </Field>
                    </div>
                </CardPanel>

                <CardPanel>
                    <div class="space-y-5">
                        <Field
                            :label="t.field_handle"
                            :instructions="handleFrozen ? t.handle_frozen : t.field_handle_help"
                            :error="errors.handle"
                            required
                        >
                            <!-- Locked rather than merely refused: the server says no
                                 either way, this stops somebody typing a name into a
                                 field that was never going to accept it. -->
                            <Input v-model="form.handle" class="font-mono" :disabled="handleFrozen" />
                        </Field>
                    </div>
                </CardPanel>
            </div>
        </div>
    </Tabs>
</template>
