<script setup>
import { ref, useId } from 'vue';
import { optionTags } from './optionTags.js';
import { SortableList } from '@statamic/cms';
import { Badge, Button, DragHandle, Dropdown, DropdownItem, DropdownMenu, Editable, Field, Input } from '@statamic/cms/ui';

const props = defineProps({
    option: { type: Object, required: true },
    t: { type: Object, required: true },
});

const id = useId();
const draft = ref('');
defineEmits(['remove']);
const { tags, add, rename, remove } = optionTags(props.option);

function addValue() {
    add(draft.value);
    draft.value = '';
}
</script>

<template>
    <div class="grid grid-cols-[auto_minmax(0,1fr)_auto] items-start gap-2">
        <DragHandle class="option-handle" />
        <div class="grid gap-2 sm:grid-cols-[1fr_2fr]">
            <Field :id="id + '-name'" :label="t.option_name" required>
                <Input :id="id + '-name'" v-model="option.name" />
            </Field>
            <Field :id="id + '-values'" :label="t.option_values" required>
                <SortableList v-model="tags" item-class="option-tag" handle-class="tag-handle" :distance="5" :mirror="false">
                    <div class="flex flex-wrap items-center gap-1">
                        <Badge v-for="(tag, index) in tags" :key="tag.id" class="option-tag" pill>
                            <DragHandle class="tag-handle" />
                            <Editable
                                :model-value="tag.value"
                                :aria-label="t.option_values + ' · ' + tag.value"
                                submit-mode="both"
                                @update:model-value="rename(tag, $event)"
                            />
                            <Button variant="ghost" size="xs" icon="x" :aria-label="t.remove_value + ' · ' + tag.value" @click="remove(index)" />
                        </Badge>
                        <div class="min-w-32 flex-1">
                            <Input :id="id + '-values'" v-model="draft" :placeholder="t.add_value" @keydown.enter.prevent.stop="addValue" :input-attrs="{ onBlur: addValue }" />
                        </div>
                    </div>
                </SortableList>
            </Field>
        </div>
        <Dropdown>
            <DropdownMenu>
                <DropdownItem variant="destructive" :text="t.remove_option" @click="$emit('remove')" />
            </DropdownMenu>
        </Dropdown>
    </div>
</template>
