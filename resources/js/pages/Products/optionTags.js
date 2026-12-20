import { computed, ref } from 'vue';

export function optionTags(option) {
    // The controller needs parallel arrays. SortableList moves the whole tag,
    // including its original value, even if the current text has changed.
    let nextId = 0;
    const items = ref(option.values.map((value, i) => ({
        id: nextId++, value, original: option.originals[i],
    })));

    const tags = computed({
        get: () => items.value,
        set(ordered) {
            items.value = ordered;
            option.values = ordered.map(tag => tag.value);
            option.originals = ordered.map(tag => tag.original);
        },
    });

    function add(input) {
        const value = input.trim();
        if (value) tags.value = [...tags.value, { id: nextId++, value, original: null }];
    }

    function rename(tag, value) {
        // Core Editable emits null on Escape.
        if (!value?.trim()) return;
        tags.value = tags.value.map(item => item === tag ? { ...tag, value: value.trim() } : item);
    }

    function remove(index) {
        tags.value = tags.value.filter((_, i) => i !== index);
    }

    return { tags, add, rename, remove };
}

// Match saved rows by original names and values while tags are being edited.
// New combinations get their IDs on save.
export function variantRows(variants, options) {
    const axes = options.filter(axis => axis.original_name != null);
    return variants.map(variant => {
        const rank = axes.map(axis => axis.originals.indexOf(variant.options[axis.original_name]));
        const complete = axes.length === Object.keys(variant.options).length && !rank.includes(-1);
        const label = complete ? axes.map((axis, i) => axis.values[rank[i]]).join(', ') : variant.label;
        return { variant, label, rank };
    }).sort((a, b) => {
        for (let i = 0; i < axes.length; i++) {
            if (a.rank[i] !== b.rank[i]) return a.rank[i] - b.rank[i];
        }
        return 0;
    });
}
