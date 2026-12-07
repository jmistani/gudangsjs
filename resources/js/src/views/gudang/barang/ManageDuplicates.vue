<template>
  <section>
    <b-card>
      <h4>Kelola Barang Duplikat</h4>
      <p class="text-muted">Pemeriksaan nama barang tanpa membedakan kapitalisasi dan spasi. Eksekusi hanya tersedia pada database testing; production tetap simulasi.</p>
      <b-button variant="outline-primary" :disabled="loading || busy" @click="load">Refresh</b-button>
      <b-form-input v-model="query" class="mt-1" placeholder="Cari nama, kode atau ID barang" />
      <b-alert v-if="resultMessage" show variant="success">{{ resultMessage }}</b-alert>
      <b-alert v-if="error" show variant="danger" class="mt-1">{{ error }}</b-alert>
      <p v-if="loading" class="mt-1">Memuat data...</p>
      <p v-else class="mt-1">{{ groups.length }} kelompok / {{ recordCount }} record</p>
    </b-card>
    <b-card>
      <h5>Riwayat Penggabungan Barang</h5>
      <b-button variant="outline-primary" :disabled="auditLoading" @click="loadAudits(1)">Muat riwayat</b-button>
      <b-alert v-if="auditError" show variant="warning" class="mt-1">{{ auditError }}</b-alert>
      <b-alert v-if="detailError" show variant="warning">{{ detailError }}</b-alert>
      <div v-if="auditDetail" class="mt-2">
        <h6>Detail audit #{{ auditDetail.payload.id }}</h6>
        <b-button size="sm" variant="outline-secondary" @click="auditDetail = null">Tutup</b-button>
        <p class="mt-1">Snapshot tersimpan (data mentah untuk pemeriksaan teknis).</p>
        <pre style="max-height: 420px; overflow: auto; white-space: pre-wrap">{{ JSON.stringify(auditDetail.snapshot, null, 2) }}</pre>
      </div>
      <div v-if="auditPage" class="table-responsive mt-1">
        <table class="table table-sm">
          <thead><tr><th>Waktu</th><th>Admin ID</th><th>Tindakan</th><th>ID utama</th><th>ID lama</th><th>Detail</th></tr></thead>
          <tbody><tr v-for="entry in auditPage.data" :key="entry.id"><td>{{ entry.created_at }}</td><td>{{ entry.actor_id }}</td><td>{{ entry.action === 'merge_testing' ? 'Merge (testing)' : entry.action === 'soft_delete_empty' ? 'Nonaktifkan barang kosong' : entry.action }}</td><td>{{ entry.main_id }}</td><td>{{ entry.source_id }}</td><td><b-button size="sm" :disabled="detailLoading" @click="loadAuditDetail(entry.id)">Lihat</b-button></td></tr></tbody>
        </table>
        <p v-if="!auditPage.data.length">Belum ada riwayat.</p>
        <b-button size="sm" :disabled="auditLoading || auditPage.current_page <= 1" @click="loadAudits(auditPage.current_page - 1)">Sebelumnya</b-button>
        <span class="mx-1">{{ auditPage.current_page }} / {{ auditPage.last_page }}</span>
        <b-button size="sm" :disabled="auditLoading || auditPage.current_page >= auditPage.last_page" @click="loadAudits(auditPage.current_page + 1)">Berikutnya</b-button>
      </div>
    </b-card>
    <b-card v-for="group in filtered" :key="group.normalized_name">
      <h5>{{ group.items[0].name }}</h5>
      <p>Stok gabungan: {{ number(group.total_qty) }} | Nilai: Rp {{ number(group.total_value) }}</p>
      <b-alert v-if="!group.compatible_units || !group.compatible_groups" show variant="warning">Satuan atau grup berbeda. Perlu pemeriksaan.</b-alert>
      <b-alert v-if="group.merge_blockers && group.merge_blockers.length" show variant="warning">
        <strong>Merge belum memenuhi pemeriksaan awal:</strong>
        <ul class="mb-0"><li v-for="reason in group.merge_blockers" :key="reason">{{ reason }}</li></ul>
        <small v-if="group.shared_journal_ids && group.shared_journal_ids.length">ID jurnal terkait: {{ group.shared_journal_ids.join(', ') }}</small>
      </b-alert>
      <b-alert v-else-if="group.merge_precheck_passed" show variant="info">Pemeriksaan awal merge lulus. Eksekusi dibatasi pada database testing.</b-alert>
      <div class="table-responsive">
        <table class="table table-sm">
          <thead><tr><th>ID / Barang</th><th>Stok</th><th>Harga rata-rata</th><th>Nilai stok</th><th>Mutasi aktif / arsip</th><th>Akun</th><th>Status</th></tr></thead>
          <tbody><tr v-for="item in group.items" :key="item.id">
            <td><router-link :to="{name:'inventory-view',params:{id:item.id}}">#{{ item.id }} — {{ item.name }}</router-link><small class="d-block">{{ item.code }}</small></td>
            <td>{{ number(item.in_stock) }} {{ item.unit }}</td><td>Rp {{ number(item.avg_value) }}</td><td>Rp {{ number(item.stock_value) }}</td>
            <td>{{ item.active_count }} / {{ item.archive_count }}</td>
            <td><div v-for="account in item.accounts" :key="account.id">{{ account.code }}: Rp {{ number(account.balance) }}</div><span v-if="!item.accounts.length">Tidak ada</span></td>
            <td><span :class="item.reconciled ? 'text-success' : 'text-danger'">{{ item.reconciled ? 'Saldo cocok' : 'Saldo berbeda' }}</span><small class="d-block">{{ item.empty_candidate ? 'Kandidat barang kosong' : 'Perlu pemeriksaan' }}</small><small v-for="reason in item.merge_blockers || []" :key="reason" class="d-block text-danger">{{ reason }}</small></td>
          </tr></tbody>
        </table>
      </div>
      <label class="mt-1">Simulasi ID barang utama</label>
      <select v-model="selected[group.normalized_name]" :disabled="busy || !!approval" class="form-control">
        <option v-for="item in group.items" :key="item.id" :value="item.id">#{{ item.id }} — {{ item.name }}</option>
      </select>
      <p class="mt-1 mb-0">ID dipertahankan: {{ selected[group.normalized_name] }} | ID kandidat: {{ group.items.filter(i => i.id !== selected[group.normalized_name]).map(i => i.id).join(', ') }} | Harga rata-rata simulasi: {{ group.compatible_units && Number(group.total_qty) > 0 ? 'Rp ' + number(Number(group.total_value) / Number(group.total_qty)) : 'Perlu pemeriksaan' }}</p>
      <small class="text-muted">Simulasi saja. Belum merupakan persetujuan penggabungan.</small>
      <div v-for="item in group.items.filter(i => i.empty_candidate && i.id !== selected[group.normalized_name])" :key="'otp-'+item.id" class="mt-1">
        <b-button :disabled="busy || loading || !group.compatible_units || !group.compatible_groups || !!approval" variant="outline-warning" @click="requestOtp(group,item,'soft_delete')">Nonaktifkan barang kosong #{{ item.id }}</b-button>
      </div>
      <div v-if="group.merge_precheck_passed && group.items.length === 2" class="mt-1">
        <b-button v-for="item in group.items.filter(i => i.id !== selected[group.normalized_name] && !i.empty_candidate)" :key="'merge-'+item.id" :disabled="busy || loading || !!approval" variant="outline-danger" @click="requestOtp(group,item,'merge')">Gabungkan barang #{{ item.id }}</b-button>
      </div>
      <div v-if="approval && approval.group === group.normalized_name" class="mt-1">
        <p>{{ approval.action === 'merge' ? 'Gabungkan barang' : 'Nonaktifkan barang kosong' }}: #{{ approval.source_id }} → #{{ approval.main_id }}. Verifikasi dapat mengeksekusi tindakan pada database testing.</p>
        <b-form-input v-model.trim="otp" maxlength="6" inputmode="numeric" placeholder="Kode OTP 6 digit" />
        <b-button class="mt-1" :disabled="busy || otp.length !== 6" @click="verifyOtp">Verifikasi OTP dan konfirmasi</b-button>
        <b-button class="mt-1 ml-1" variant="outline-secondary" :disabled="busy" @click="approval = null; otp = ''">Batal</b-button>
      </div>
      <b-alert v-if="notice && notice.group === group.normalized_name" show :variant="notice.variant" class="mt-1">{{ notice.message }}</b-alert>
    </b-card>
  </section>
</template>
<script>
import axios from '@axios'
import { BCard, BButton, BFormInput, BAlert } from 'bootstrap-vue'
export default {
  components: { BCard, BButton, BFormInput, BAlert },
  data() { return { groups: [], selected: {}, query: '', loading: false, error: '', busy: false, approval: null, otp: '', notice: null, resultMessage: '', auditPage: null, auditLoading: false, auditError: '', auditDetail: null, detailLoading: false, detailError: '' } },
  computed: {
    recordCount() { return this.groups.reduce((n,g) => n + g.items.length, 0) },
    filtered() {
      const q = this.query.toLowerCase().replace(/\s/g, '')
      return this.groups.filter(g => g.items.some(i => [i.name,i.code,String(i.id)].some(v => String(v || '').toLowerCase().replace(/\s/g,'').includes(q))))
    },
  },
  created() { this.load() },
  methods: {
    number(v) { return Number(v).toLocaleString('id-ID', {maximumFractionDigits:2}) },
    async loadAuditDetail(id) {
      this.detailLoading = true; this.detailError = ''; this.auditDetail = null
      try {
        const r = await axios.get('admin/inventory-duplicates/audits/' + id)
        this.auditDetail = r.data
      } catch(e) { this.detailError = 'Gagal memuat detail audit.' }
      finally { this.detailLoading = false }
    },
    async loadAudits(page) {
      this.auditLoading = true; this.auditError = ''
      try {
        const r = await axios.get('admin/inventory-duplicates/audits', {params:{page}})
        this.auditPage = r.data.available ? r.data.payload : null
        if (!r.data.available) this.auditError = 'Tabel audit belum tersedia.'
      } catch(e) { this.auditError = 'Gagal memuat riwayat audit.' }
      finally { this.auditLoading = false }
    },
    async requestOtp(group,item,action) {
      if (this.busy || this.approval) return
      this.busy = true; this.approval = null; this.otp = ''; this.notice = null
      const payload = {main_id: this.selected[group.normalized_name], source_id: item.id, action}
      try {
        const r = await axios.post('admin/inventory-duplicates/approval',payload)
        this.approval = {...payload,group:group.normalized_name}
        this.notice = {group:group.normalized_name,variant:'success',message:r.data.message}
      } catch(e) { this.notice = {group:group.normalized_name,variant:'danger',message:(e.response && e.response.data && e.response.data.message) || 'Gagal meminta OTP.'} }
      finally { this.busy = false }
    },
    async verifyOtp() {
      const a = this.approval
      if (!a || this.busy) return
      this.busy = true
      try {
        const r = await axios.post('admin/inventory-duplicates/verify',{main_id:a.main_id,source_id:a.source_id,action:a.action,otp:this.otp})
        this.approval = null; this.otp = ''
        if (r.data.executed) { await this.load(); this.resultMessage = r.data.message; await this.loadAudits(1) }
        else this.notice = {group:a.group,variant:'success',message:r.data.message}
      } catch(e) { this.notice = {group:a.group,variant:'danger',message:(e.response && e.response.data && e.response.data.message) || 'Verifikasi gagal.'} }
      finally { this.busy = false }
    },
    async load() {
      this.approval = null; this.otp = ''; this.notice = null; this.loading = true; this.error = ''; this.groups = []; this.selected = {}
      try {
        const r = await axios.get('admin/inventory-duplicates')
        this.groups = r.data.payload
        this.groups.forEach(g => this.$set(this.selected,g.normalized_name,(g.items.find(i => !i.empty_candidate) || g.items[0]).id))
      } catch(e) { this.error = (e.response && e.response.data && e.response.data.message) || 'Gagal memuat data.' }
      finally { this.loading = false }
    },
  },
}
</script>
