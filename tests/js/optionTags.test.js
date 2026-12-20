import assert from 'node:assert/strict';
import test from 'node:test';
import { reactive } from 'vue';
import { optionTags, variantRows } from '../../resources/js/pages/Products/optionTags.js';

function sizes() {
    return reactive({ name: 'Size', original_name: 'Size', values: ['S', 'M'], originals: ['S', 'M'] });
}

test('renaming before and after a drag preserves both origins', () => {
    const option = sizes();
    const { tags, rename } = optionTags(option);
    rename(tags.value[1], 'Medium');
    tags.value = [...tags.value].reverse();
    rename(tags.value[0], 'Mittel');
    rename(tags.value[0], null);
    assert.deepEqual(option.values, ['Mittel', 'S']);
    assert.deepEqual(option.originals, ['M', 'S']);
});

test('removing and readding a tag creates a new identity even after sorting', () => {
    const option = sizes();
    const { tags, add, remove } = optionTags(option);
    const old = tags.value[0].id;
    remove(0);
    add('  ');
    add(' S ');
    tags.value = [...tags.value].reverse();
    assert.notEqual(tags.value[0].id, old);
    assert.deepEqual(option.values, ['S', 'M']);
    assert.deepEqual(option.originals, [null, 'M']);
});

test('dragging axes and values immediately reorders labels without moving edits to another SKU', () => {
    const size = sizes();
    const colour = { original_name: 'Colour', originals: ['Black', 'White'], values: ['Black', 'White'] };
    const variants = ['S', 'M'].flatMap(Size => colour.values.map(Colour => ({ options: { Size, Colour } })));
    const { tags, rename } = optionTags(size);
    tags.value = [...tags.value].reverse();
    rename(tags.value[0], 'Medium');
    const rows = variantRows(variants, [size, colour]);
    assert.deepEqual(rows.map(row => row.label), ['Medium, Black', 'Medium, White', 'S, Black', 'S, White']);
    rows[1].variant.amount_cent = 1299;
    const swapped = variantRows(variants, [colour, size]);
    assert.deepEqual(swapped.map(row => row.label), ['Black, Medium', 'Black, S', 'White, Medium', 'White, S']);
    assert.equal(swapped[2].variant, variants[3]);
    assert.equal(swapped[2].variant.amount_cent, 1299);
});
