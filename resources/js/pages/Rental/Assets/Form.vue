<script setup lang="ts">
import { usePermission } from '@/composables/usePermission';
const { can } = usePermission();
import FormField from '@/components/FormField.vue';
import FormSelect from '@/components/FormSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

type LibraryItem = { code: string; name: string; name_bn: string | null };
type Requisition = { id: number; po_no: string; order_date: string; vendor: string | null; store: string | null; total: number };
type StaffRow = { id: number; code: string; name: string; building: string | null };
type RegisterRow = {
    id: number;
    name: string;
    department_label: string | null;
    category: string;
    category_label: string | null;
    building: string | null;
    code: string | null;
    purchase_date: string | null;
    price: number | null;
    status: string;
};

const props = defineProps<{
    asset: Record<string, any> | null;
    buildings: { id: number; name: string }[];
    vendors: { id: number; name: string }[];
    categories: LibraryItem[];
    departments: LibraryItem[];
    statuses: string[];
    requisitions: Requisition[];
    staff: StaffRow[];
    vendorTypes: string[];
}>();

const { t, locale } = useI18n();
const page = usePage();
const editing = !!props.asset;
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: t('nav.dashboard'), href: '/dashboard' },
    { title: t('nav.rental.assets'), href: '/rental/assets' },
    { title: editing ? t('assets.edit') : t('assets.add'), href: '#' },
]);

const itemName = (item: LibraryItem) => (locale.value === 'bn' && item.name_bn ? item.name_bn : item.name);

const a = props.asset;
const form = useForm({
    building_id: (a?.building_id ?? (props.buildings.length === 1 ? props.buildings[0].id : '')) as number | string,
    department: a?.department ?? '',
    category: a?.category ?? (props.categories.some((c) => c.code === 'lift') ? 'lift' : (props.categories[0]?.code ?? '')),
    code: a?.code ?? '',
    brand: a?.brand ?? '',
    model: a?.model ?? '',
    serial_no: a?.serial_no ?? '',
    specification: a?.specification ?? '',
    installed_on: a?.installed_on ?? '',
    purchase_price: a?.purchase_price ?? '',
    purchase_order_id: (a?.purchase_order_id ?? '') as number | string,
    warranty_until: a?.warranty_until ?? '',
    vendor_id: a?.vendor_id ?? '',
    staff_id: (a?.staff_id ?? '') as number | string,
    status: a?.status ?? 'active',
    notes: a?.notes ?? '',
});

const picker = ref<'requisition' | 'staff' | null>(null);
const pickerSearch = ref('');
const requisitionLabel = computed(() => {
    if (!form.purchase_order_id) return '';
    const row = props.requisitions.find((r) => r.id === Number(form.purchase_order_id));
    return row?.po_no ?? a?.purchase_order_no ?? '';
});
const staffLabel = computed(() => {
    if (!form.staff_id) return '';
    const row = props.staff.find((s) => s.id === Number(form.staff_id));
    if (row) return `${row.code} · ${row.name}`;
    return a?.staff_code ? `${a.staff_code}${a.staff_name ? ` · ${a.staff_name}` : ''}` : '';
});
const requisitionRows = computed(() => {
    const q = pickerSearch.value.trim().toLowerCase();
    return props.requisitions.filter((r) => !q || [r.po_no, r.vendor, r.store, r.order_date].filter(Boolean).join(' ').toLowerCase().includes(q));
});
const staffRows = computed(() => {
    const q = pickerSearch.value.trim().toLowerCase();
    return props.staff.filter((s) => !q || [s.code, s.name, s.building].filter(Boolean).join(' ').toLowerCase().includes(q));
});
const openPicker = (kind: 'requisition' | 'staff') => {
    pickerSearch.value = '';
    picker.value = kind;
};
const chooseRequisition = (row: Requisition) => {
    form.purchase_order_id = row.id;
    picker.value = null;
};
const chooseStaff = (row: StaffRow) => {
    form.staff_id = row.id;
    picker.value = null;
};

const libraryOpen = ref<'department' | 'type' | null>(null);
const library = useForm({ name: '', name_bn: '', code: '' });
const vendorOpen = ref(false);
const vendorForm = useForm({
    name: '',
    type: props.vendorTypes.includes('service') ? 'service' : (props.vendorTypes[0] ?? 'service'),
    phone: '',
});

const openLibrary = (kind: 'department' | 'type') => {
    library.reset();
    library.clearErrors();
    libraryOpen.value = kind;
};

const openVendor = () => {
    vendorForm.reset();
    vendorForm.clearErrors();
    vendorForm.type = props.vendorTypes.includes('service') ? 'service' : (props.vendorTypes[0] ?? 'service');
    vendorOpen.value = true;
};

const saveVendor = () => {
    vendorForm.post(route('rental.assets.vendors.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const id = page.props.flash.created_vendor;
            if (id) form.vendor_id = id;
            vendorOpen.value = false;
            vendorForm.reset();
        },
    });
};

const saveLibrary = () => {
    const kind = libraryOpen.value;
    if (!kind) return;
    library.post(route(kind === 'department' ? 'rental.assets.departments.store' : 'rental.assets.types.store'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            const flash = page.props.flash;
            if (kind === 'department' && flash.created_department) form.department = flash.created_department;
            if (kind === 'type' && flash.created_type) form.category = flash.created_type;
            libraryOpen.value = null;
            library.reset();
        },
    });
};

const submit = () => (editing ? form.put(route('rental.assets.update', a!.id)) : form.post(route('rental.assets.store')));
const remove = () => confirm(t('common.confirm_delete')) && router.delete(route('rental.assets.destroy', a!.id));

const register = reactive({
    name: '',
    departments: [] as string[],
    categories: [] as string[],
    statuses: [] as string[],
    purchased_from: '',
    purchased_to: '',
});
const registerRows = ref<RegisterRow[]>([]);
const registerTotal = ref(0);
const registerTruncated = ref(false);
const registerSearched = ref(false);
const registerBusy = ref(false);
const registerError = ref('');

const registerQuery = () => {
    const q = new URLSearchParams();
    if (register.name.trim()) q.set('name', register.name.trim());
    register.departments.forEach((code) => q.append('department[]', code));
    register.categories.forEach((code) => q.append('category[]', code));
    register.statuses.forEach((status) => q.append('status[]', status));
    if (register.purchased_from) q.set('purchased_from', register.purchased_from);
    if (register.purchased_to) q.set('purchased_to', register.purchased_to);
    return q.toString();
};

const searchRegister = async () => {
    registerBusy.value = true;
    registerError.value = '';
    try {
        const res = await fetch(`${route('rental.assets.register')}?${registerQuery()}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        if (!res.ok) {
            registerError.value = t('assets.register_none');
            return;
        }
        const data = await res.json();
        registerRows.value = data.rows ?? [];
        registerTotal.value = data.total ?? registerRows.value.length;
        registerTruncated.value = !!data.truncated;
        registerSearched.value = true;
    } finally {
        registerBusy.value = false;
    }
};

const clearRegister = () => {
    register.name = '';
    register.departments = [];
    register.categories = [];
    register.statuses = [];
    register.purchased_from = '';
    register.purchased_to = '';
    registerRows.value = [];
    registerTotal.value = 0;
    registerTruncated.value = false;
    registerSearched.value = false;
    registerError.value = '';
};

const printRegister = () => {
    window.open(`${route('rental.assets.register.pdf')}?${registerQuery()}`, '_blank');
};

const categoryName = (code: string, label: string | null) => {
    const item = props.categories.find((c) => c.code === code);
    return item ? itemName(item) : label || code;
};
</script>

<template>
    <Head :title="editing ? t('assets.edit') : t('assets.add')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-4 p-4">
            <h1 class="text-2xl font-semibold">{{ editing ? t('assets.edit') : t('assets.add') }}</h1>
            <Card>
                <CardContent class="pt-6">
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="submit">
                        <FormField :label="t('units.building')" for="a_building" :error="form.errors.building_id">
                            <FormSelect id="a_building" v-model="form.building_id" :placeholder="t('common.select')" :disabled="editing" required>
                                <option v-for="b in buildings" :key="b.id" :value="b.id">{{ b.name }}</option>
                            </FormSelect>
                        </FormField>
                        <FormField :label="t('assets.department')" for="a_dept" :error="form.errors.department">
                            <div class="flex gap-2">
                                <FormSelect id="a_dept" v-model="form.department" :placeholder="t('common.select')" required class="min-w-0 flex-1">
                                    <option v-for="d in departments" :key="d.code" :value="d.code">{{ itemName(d) }}</option>
                                </FormSelect>
                                <Button v-if="can('rental.assets.add_department')" type="button" variant="outline" class="shrink-0" @click="openLibrary('department')">{{ t('assets.add_department') }}</Button>
                            </div>
                        </FormField>
                        <FormField :label="t('assets.category')" for="a_cat" :error="form.errors.category">
                            <div class="flex gap-2">
                                <FormSelect id="a_cat" v-model="form.category" class="min-w-0 flex-1">
                                    <option v-for="c in categories" :key="c.code" :value="c.code">{{ itemName(c) }}</option>
                                </FormSelect>
                                <Button v-if="can('rental.assets.add_type')" type="button" variant="outline" class="shrink-0" @click="openLibrary('type')">{{ t('assets.add_type') }}</Button>
                            </div>
                        </FormField>
                        <FormField :label="t('assets.code')" for="a_code" :error="form.errors.code"><Input id="a_code" v-model="form.code" /></FormField>
                        <FormField :label="t('assets.brand')" for="a_brand" :error="form.errors.brand"><Input id="a_brand" v-model="form.brand" /></FormField>
                        <FormField :label="t('assets.model')" for="a_model" :error="form.errors.model"><Input id="a_model" v-model="form.model" /></FormField>
                        <FormField :label="t('assets.serial_no')" for="a_serial" :error="form.errors.serial_no"><Input id="a_serial" v-model="form.serial_no" /></FormField>
                        <FormField :label="t('assets.specification')" for="a_spec" :error="form.errors.specification"><Input id="a_spec" v-model="form.specification" /></FormField>
                        <FormField :label="t('assets.purchase_date')" for="a_inst" :error="form.errors.installed_on"><Input id="a_inst" type="date" v-model="form.installed_on" /></FormField>
                        <FormField :label="t('assets.purchase_price')" for="a_price" :error="form.errors.purchase_price"><Input id="a_price" type="number" min="0" step="0.01" v-model="form.purchase_price" /></FormField>
                        <FormField :label="t('assets.purchase_requisition')" for="a_po" :error="form.errors.purchase_order_id">
                            <div class="flex gap-2">
                                <Input id="a_po" :model-value="requisitionLabel" readonly class="min-w-0 flex-1" />
                                <Button type="button" variant="outline" class="shrink-0" @click="openPicker('requisition')">{{ t('assets.browse') }}</Button>
                                <Button v-if="form.purchase_order_id" type="button" variant="ghost" class="shrink-0" @click="form.purchase_order_id = ''">{{ t('assets.clear') }}</Button>
                            </div>
                        </FormField>
                        <FormField :label="t('assets.warranty_until')" for="a_war" :error="form.errors.warranty_until"><Input id="a_war" type="date" v-model="form.warranty_until" /></FormField>
                        <FormField :label="t('assets.vendor')" for="a_vendor" :error="form.errors.vendor_id">
                            <div class="flex gap-2">
                                <FormSelect id="a_vendor" v-model="form.vendor_id" :placeholder="t('common.select')" class="min-w-0 flex-1"><option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option></FormSelect>
                                <Button v-if="can('rental.assets.add_vendor')" type="button" variant="outline" class="shrink-0" @click="openVendor">{{ t('assets.add_vendor') }}</Button>
                            </div>
                        </FormField>
                        <FormField :label="t('assets.staff_id')" for="a_staff" :error="form.errors.staff_id">
                            <div class="flex gap-2">
                                <Input id="a_staff" :model-value="staffLabel" readonly class="min-w-0 flex-1" />
                                <Button type="button" variant="outline" class="shrink-0" @click="openPicker('staff')">{{ t('assets.browse') }}</Button>
                                <Button v-if="form.staff_id" type="button" variant="ghost" class="shrink-0" @click="form.staff_id = ''">{{ t('assets.clear') }}</Button>
                            </div>
                        </FormField>
                        <FormField :label="t('common.status')" for="a_status" :error="form.errors.status">
                            <FormSelect id="a_status" v-model="form.status"><option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.asset_status.${s}`) }}</option></FormSelect>
                        </FormField>
                        <FormField :label="t('common.notes')" for="a_notes" :error="form.errors.notes" class="md:col-span-3"><Input id="a_notes" v-model="form.notes" /></FormField>

                        <div class="flex gap-2 md:col-span-3">
                            <Button type="submit" :disabled="form.processing">{{ editing ? t('common.update') : t('common.save') }}</Button>
                            <Button as-child variant="ghost"><Link :href="editing ? route('rental.assets.show', a!.id) : route('rental.assets.index')">{{ t('common.cancel') }}</Link></Button>
                            <Button v-if="editing && can('rental.assets.delete')" type="button" variant="ghost" class="ml-auto text-red-600" @click="remove">{{ t('common.delete') }}</Button>
                        </div>
                        <p v-if="editing" class="text-xs text-muted-foreground md:col-span-3">{{ t('assets.retire_hint') }}</p>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="pt-6">
                    <h2 class="text-lg font-semibold">{{ t('assets.register_title') }}</h2>
                    <p class="mt-1 text-sm text-muted-foreground">{{ t('assets.register_hint') }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">{{ t('assets.multi_hint') }}</p>
                    <form class="mt-4 grid gap-3 md:grid-cols-3" @submit.prevent="searchRegister">
                        <FormField :label="t('assets.item_name')" for="reg_name">
                            <Input id="reg_name" v-model="register.name" />
                        </FormField>
                        <FormField :label="t('assets.department')" for="reg_department">
                            <select id="reg_department" v-model="register.departments" multiple class="min-h-24 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 shadow-sm dark:border-border dark:bg-card dark:text-foreground">
                                <option v-for="d in departments" :key="d.code" :value="d.code">{{ itemName(d) }}</option>
                            </select>
                        </FormField>
                        <FormField :label="t('assets.category')" for="reg_type">
                            <select id="reg_type" v-model="register.categories" multiple class="min-h-24 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 shadow-sm dark:border-border dark:bg-card dark:text-foreground">
                                <option v-for="c in categories" :key="c.code" :value="c.code">{{ itemName(c) }}</option>
                            </select>
                        </FormField>
                        <FormField :label="t('assets.purchase_from')" for="reg_from">
                            <Input id="reg_from" v-model="register.purchased_from" type="date" />
                        </FormField>
                        <FormField :label="t('assets.purchase_to')" for="reg_to">
                            <Input id="reg_to" v-model="register.purchased_to" type="date" />
                        </FormField>
                        <FormField :label="t('common.status')" for="reg_status">
                            <select id="reg_status" v-model="register.statuses" multiple class="min-h-24 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-900 shadow-sm dark:border-border dark:bg-card dark:text-foreground">
                                <option v-for="s in statuses" :key="s" :value="s">{{ t(`enums.asset_status.${s}`) }}</option>
                            </select>
                        </FormField>
                        <div class="flex flex-wrap gap-2 md:col-span-3">
                            <Button type="submit" :disabled="registerBusy">{{ t('assets.search_list') }}</Button>
                            <Button type="button" variant="outline" :disabled="!registerSearched" @click="printRegister">{{ t('assets.print_pdf') }}</Button>
                            <Button type="button" variant="ghost" @click="clearRegister">{{ t('common.clear') }}</Button>
                        </div>
                    </form>

                    <p v-if="registerError" class="mt-3 text-sm text-red-600">{{ registerError }}</p>
                    <p v-else-if="!registerSearched" class="mt-4 text-sm text-muted-foreground">{{ t('assets.register_waiting') }}</p>
                    <div v-else class="mt-4 overflow-x-auto">
                        <p class="mb-2 text-sm text-muted-foreground">{{ t('assets.register_count', { n: registerTotal }) }}</p>
                        <p v-if="registerTruncated" class="mb-2 text-xs text-muted-foreground">{{ t('assets.register_truncated', { n: registerRows.length }) }}</p>
                        <table class="w-full min-w-[760px] text-sm">
                            <thead class="border-b bg-muted/50 text-left">
                                <tr>
                                    <th class="px-3 py-2">{{ t('assets.item_name') }}</th>
                                    <th class="px-3 py-2">{{ t('assets.department') }}</th>
                                    <th class="px-3 py-2">{{ t('assets.category') }}</th>
                                    <th class="px-3 py-2">{{ t('units.building') }}</th>
                                    <th class="px-3 py-2">{{ t('assets.code') }}</th>
                                    <th class="px-3 py-2">{{ t('assets.purchase_date') }}</th>
                                    <th class="px-3 py-2">{{ t('assets.purchase_price') }}</th>
                                    <th class="px-3 py-2">{{ t('common.status') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in registerRows" :key="r.id" class="border-b last:border-0">
                                    <td class="px-3 py-2">
                                        <Link :href="route('rental.assets.show', r.id)" class="font-medium hover:underline">{{ r.name }}</Link>
                                    </td>
                                    <td class="px-3 py-2">{{ r.department_label || '—' }}</td>
                                    <td class="px-3 py-2">{{ categoryName(r.category, r.category_label) }}</td>
                                    <td class="px-3 py-2">{{ r.building }}</td>
                                    <td class="px-3 py-2">{{ r.code }}</td>
                                    <td class="px-3 py-2">{{ r.purchase_date || '—' }}</td>
                                    <td class="px-3 py-2">{{ r.price === null ? '—' : r.price.toLocaleString() }}</td>
                                    <td class="px-3 py-2">{{ t(`enums.asset_status.${r.status}`) }}</td>
                                </tr>
                                <tr v-if="registerRows.length === 0">
                                    <td colspan="8" class="px-3 py-8 text-center text-muted-foreground">{{ t('assets.register_none') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>
        </div>

        <Dialog :open="libraryOpen !== null" @update:open="(open) => !open && (libraryOpen = null)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{{ libraryOpen === 'type' ? t('assets.add_type') : t('assets.add_department') }}</DialogTitle>
                </DialogHeader>
                <form class="grid gap-3" @submit.prevent="saveLibrary">
                    <FormField :label="t('common.name')" for="lib_name" :error="library.errors.name"><Input id="lib_name" v-model="library.name" required /></FormField>
                    <FormField :label="t('master.name_bn')" for="lib_bn" :error="library.errors.name_bn"><Input id="lib_bn" v-model="library.name_bn" /></FormField>
                    <FormField :label="t('assets.code_optional')" for="lib_code" :error="library.errors.code"><Input id="lib_code" v-model="library.code" /></FormField>
                    <DialogFooter>
                        <Button type="button" variant="ghost" @click="libraryOpen = null">{{ t('common.cancel') }}</Button>
                        <Button type="submit" :disabled="library.processing">{{ t('common.save') }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="vendorOpen" @update:open="(open) => vendorOpen = open">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{{ t('assets.add_vendor') }}</DialogTitle>
                </DialogHeader>
                <form class="grid gap-3" @submit.prevent="saveVendor">
                    <FormField :label="t('common.name')" for="vendor_name" :error="vendorForm.errors.name"><Input id="vendor_name" v-model="vendorForm.name" required /></FormField>
                    <FormField :label="t('vendors.type')" for="vendor_type" :error="vendorForm.errors.type">
                        <FormSelect id="vendor_type" v-model="vendorForm.type">
                            <option v-for="o in vendorTypes" :key="o" :value="o">{{ t(`enums.vendor_type.${o}`) }}</option>
                        </FormSelect>
                    </FormField>
                    <FormField :label="t('common.phone')" for="vendor_phone" :error="vendorForm.errors.phone"><Input id="vendor_phone" v-model="vendorForm.phone" /></FormField>
                    <DialogFooter>
                        <Button type="button" variant="ghost" @click="vendorOpen = false">{{ t('common.cancel') }}</Button>
                        <Button type="submit" :disabled="vendorForm.processing">{{ t('common.save') }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="picker !== null" @update:open="(open) => !open && (picker = null)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ picker === 'staff' ? t('assets.staff_id') : t('assets.purchase_requisition') }}</DialogTitle>
                </DialogHeader>
                <Input v-model="pickerSearch" :placeholder="picker === 'staff' ? t('assets.staff_search') : t('assets.requisition_search')" />
                <div class="max-h-80 overflow-y-auto rounded-md border">
                    <template v-if="picker === 'requisition'">
                        <button v-for="r in requisitionRows" :key="r.id" type="button" class="flex w-full flex-col border-b px-3 py-2 text-left text-sm last:border-0 hover:bg-muted" @click="chooseRequisition(r)">
                            <span class="font-medium">{{ r.po_no }}</span>
                            <span class="text-xs text-muted-foreground">{{ [r.order_date, r.vendor, r.store, r.total.toLocaleString()].filter(Boolean).join(' · ') }}</span>
                        </button>
                        <p v-if="requisitionRows.length === 0" class="px-3 py-6 text-center text-sm text-muted-foreground">{{ t('assets.no_approved') }}</p>
                    </template>
                    <template v-else>
                        <button v-for="s in staffRows" :key="s.id" type="button" class="flex w-full flex-col border-b px-3 py-2 text-left text-sm last:border-0 hover:bg-muted" @click="chooseStaff(s)">
                            <span class="font-medium">{{ s.code }} · {{ s.name }}</span>
                            <span v-if="s.building" class="text-xs text-muted-foreground">{{ s.building }}</span>
                        </button>
                        <p v-if="staffRows.length === 0" class="px-3 py-6 text-center text-sm text-muted-foreground">{{ t('assets.no_staff') }}</p>
                    </template>
                </div>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
