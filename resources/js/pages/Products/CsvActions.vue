<script>
import { router } from '@statamic/cms/inertia';
import { Alert, Button, Modal } from '@statamic/cms/ui';

export default {
    components: { Alert, Button, Modal },
    props: { csv: { type: Object, required: true } },
    emits: ['applied'],
    data() {
        return { open: false, busy: false, file: null, report: null, error: null, downloading: false };
    },
    computed: {
        t() { return this.csv.t; },
    },
    methods: {
        async download() {
            this.downloading = true;
            try {
                const { data, headers } = await this.$axios.get(this.csv.exportUrl, { responseType: 'blob' });
                const link = document.createElement('a');
                link.href = URL.createObjectURL(data);
                link.download = 'products.csv';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                if (Number(headers['x-restricted-count'])) Statamic.$toast.info(this.t.restricted);
            } catch {
                Statamic.$toast.error(this.t.failed);
            } finally {
                this.downloading = false;
            }
        },
        start() {
            this.file = this.report = this.error = null;
            this.open = true;
        },
        async submit() {
            if (this.busy) return;
            this.busy = true;
            this.error = null;
            const token = this.report?.token;
            if (token) {
                router.post(this.csv.applyUrl, { token }, {
                    preserveScroll: true,
                    onSuccess: () => {
                        this.open = false;
                        this.$emit('applied');
                    },
                    onError: (errors) => {
                        this.report = null;
                        this.error = Object.values(errors).join(' ');
                    },
                    onFinish: () => { this.busy = false; },
                });
                return;
            }

            // Preview is a read-only multipart request. Only Apply changes the listing.
            try {
                const { data } = await this.$axios.postForm(this.csv.previewUrl, { file: this.file });
                this.report = data;
            } catch (error) {
                this.report = null;
                this.error = error.response?.status === 422 ? error.response.data.message : this.t.failed;
            } finally {
                this.busy = false;
            }
        },
    },
};
</script>

<template>
    <Button :text="t.export" :loading="downloading" :disabled="downloading" @click="download" />
    <Button :text="t.import" @click="start" />
    <Modal v-model:open="open" :title="t.import" :dismissible="!busy">
        <div class="space-y-4">
            <label class="block">
                {{ t.file }}
                <input type="file" class="block mt-2" accept=".csv,.tsv,.txt" :disabled="busy"
                    @change="file = $event.target.files[0]; report = error = null" />
            </label>
            <p>{{ t.limit }} {{ t.restricted }}</p>
            <Alert v-if="error" variant="error" :text="error" />
            <template v-if="report">
                <strong>{{ report.summary }}</strong>
                <div class="max-h-80 overflow-auto space-y-3 break-words">
                    <Alert v-for="(messages, line) in report.errors" :key="line" variant="error"
                        :text="t.line + ' ' + line + ' · ' + messages.join(' ')" />
                    <div v-for="change in report.changes" :key="change.id">
                        <strong>{{ t.line }} {{ change.line }} · {{ change.id }}</strong>
                        <div v-for="([before, after], field) in change.fields" :key="field">
                            {{ field }} · {{ t.before }} {{ before ?? 'NULL' }} → {{ t.after }} {{ after ?? 'NULL' }}
                        </div>
                    </div>
                </div>
            </template>
        </div>
        <template #footer>
            <Button :text="t.cancel" :disabled="busy" @click="open = false" />
            <Button variant="primary" :text="report?.token ? t.apply : t.preview"
                :loading="busy" :disabled="busy || !file || !!(report && !report.token)" @click="submit" />
        </template>
    </Modal>
</template>
