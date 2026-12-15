import { useState } from 'react';
import { TABS } from '../../utils/constants';
import type { FeeAppState } from '../../hooks/useFeeApp';

interface RecordModalProps {
  app: FeeAppState;
}

const VOUCHER_PREFIX_KEY = 'voucherLastPrefix';

export function RecordModal({ app }: RecordModalProps) {
  const {
    modalType,
    formData,
    setFormData,
    editingId,
    handleSave,
    viewDiscountAttachment,
    handleRegChange,
    fetchNextVoucherNumber,
    setShowModal,
    data,
    togglePermission,
    norm,
    uniqueSessions,
  } = app;

  const [customBank, setCustomBank] = useState(() => {
    const bankValue = String(formData.bank || '');
    return bankValue !== '' && bankValue !== 'Cash' && !data.banks.some((b) => b.name === bankValue);
  });

  const [customSem, setCustomSem] = useState(() => {
    const semValue = String(formData.sem || '');
    return semValue !== '' && !uniqueSessions.includes(semValue);
  });

  const [customParticular, setCustomParticular] = useState(() => {
    const val = String(formData.particulars || '');
    return val !== '' && !data.particulars.some((p) => p.name === val);
  });

  const [voucherPrefix, setVoucherPrefix] = useState(() => {
    if (editingId) {
      const challan = String(formData.challan_no || '');
      const idx = challan.lastIndexOf('-');
      return idx > 0 ? challan.slice(0, idx) : '';
    }
    try {
      return localStorage.getItem(VOUCHER_PREFIX_KEY) || '';
    } catch {
      return '';
    }
  });
  const [voucherNumberBusy, setVoucherNumberBusy] = useState(false);

  const generateVoucherNumber = async (prefix: string, extraFields: Record<string, unknown> = {}) => {
    const p = prefix.trim();
    if (!p) return;
    setVoucherNumberBusy(true);
    try {
      const challanNo = await fetchNextVoucherNumber(p);
      setFormData({ ...formData, ...extraFields, ...(challanNo ? { challan_no: challanNo } : {}) });
      if (challanNo) {
        try {
          localStorage.setItem(VOUCHER_PREFIX_KEY, p);
        } catch {
          /* ignore */
        }
      }
    } finally {
      setVoucherNumberBusy(false);
    }
  };

  const handleParticularChange = async (value: string) => {
    if (value === '__other__') {
      setCustomParticular(true);
      setFormData({ ...formData, particulars: '' });
      return;
    }
    setCustomParticular(false);
    const p = data.particulars.find((pt) => pt.name === value);
    if (p?.prefix) {
      setVoucherPrefix(p.prefix);
      await generateVoucherNumber(p.prefix, { particulars: value });
    } else {
      setFormData({ ...formData, particulars: value });
    }
  };

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 z-[100] flex items-center justify-center p-4">
      <div className="bg-white rounded-xl shadow-2xl w-full max-w-lg p-6 max-h-[90vh] overflow-y-auto">
        <h3 className="text-xl font-bold mb-4 capitalize">Add/Edit {modalType.slice(0, -1)}</h3>
        <form onSubmit={handleSave} className="space-y-4">
          {modalType === 'students' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                required
                placeholder="Full Name"
                className="w-full border p-2 rounded"
                value={String(formData.name || '')}
                onChange={(e) => setFormData({ ...formData, name: e.target.value })}
              />
              <div className="grid grid-cols-2 gap-4">
                <input
                  placeholder="Degree (e.g. BSCAF)"
                  className="w-full border p-2 rounded"
                  value={String(formData.degree || '')}
                  onChange={(e) => setFormData({ ...formData, degree: e.target.value })}
                />
                <input
                  placeholder="Batch (e.g. Fall 2023)"
                  className="w-full border p-2 rounded"
                  value={String(formData.batch || '')}
                  onChange={(e) => setFormData({ ...formData, batch: e.target.value })}
                />
              </div>
              <div className="grid grid-cols-2 gap-4">
                <input
                  placeholder="Mobile #"
                  className="w-full border p-2 rounded"
                  value={String(formData.mobile || '')}
                  onChange={(e) => setFormData({ ...formData, mobile: e.target.value })}
                />
                <input
                  placeholder="Email (Optional)"
                  className="w-full border p-2 rounded"
                  value={String(formData.email || '')}
                  onChange={(e) => setFormData({ ...formData, email: e.target.value })}
                />
              </div>
              <input
                type="number"
                placeholder="Total Package Amount (Optional)"
                className="w-full border p-2 rounded"
                value={String(formData.total_package || '')}
                onChange={(e) => setFormData({ ...formData, total_package: e.target.value })}
              />
              <input
                placeholder="Reference / Referred By (Optional)"
                className="w-full border p-2 rounded"
                value={String(formData.reference || '')}
                onChange={(e) => setFormData({ ...formData, reference: e.target.value })}
              />
            </>
          )}

          {modalType === 'fees' && (
            <>
              <div className="bg-blue-50 p-3 rounded text-xs text-blue-800 mb-2">
                <strong>Note:</strong> Fee Structure applies to ALL semesters for this Degree & Batch.
              </div>
              <div className="grid grid-cols-2 gap-4">
                <input
                  required
                  placeholder="Degree"
                  className="w-full border p-2 rounded"
                  value={String(formData.degree || '')}
                  onChange={(e) => setFormData({ ...formData, degree: e.target.value })}
                />
                <input
                  required
                  placeholder="Batch"
                  className="w-full border p-2 rounded"
                  value={String(formData.batch || '')}
                  onChange={(e) => setFormData({ ...formData, batch: e.target.value })}
                />
              </div>
              <div className="grid grid-cols-2 gap-4">
                <input
                  type="number"
                  placeholder="Fee Per Credit Hour"
                  className="w-full border p-2 rounded"
                  value={String(formData.per_cr_fee || '')}
                  onChange={(e) => setFormData({ ...formData, per_cr_fee: e.target.value })}
                />
                <input
                  type="number"
                  placeholder="Fee Per Subject/Course"
                  className="w-full border p-2 rounded"
                  value={String(formData.per_course_fee || '')}
                  onChange={(e) => setFormData({ ...formData, per_course_fee: e.target.value })}
                />
              </div>
              <div className="grid grid-cols-2 gap-4">
                <input
                  type="number"
                  placeholder="Registration Fee (Semester)"
                  className="w-full border p-2 rounded"
                  value={String(formData.reg_fee || '')}
                  onChange={(e) => setFormData({ ...formData, reg_fee: e.target.value })}
                />
                <input
                  type="number"
                  placeholder="Other Charges (Semester)"
                  className="w-full border p-2 rounded"
                  value={String(formData.other_fee || '')}
                  onChange={(e) => setFormData({ ...formData, other_fee: e.target.value })}
                />
              </div>
            </>
          )}

          {modalType === 'enrollments' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              <input
                required
                placeholder="Semester (e.g. Spring 2024)"
                className="w-full border p-2 rounded"
                value={String(formData.semester || '')}
                onChange={(e) => setFormData({ ...formData, semester: e.target.value })}
              />
              <div className="grid grid-cols-2 gap-4">
                <input
                  type="number"
                  placeholder="Credit Hours"
                  className="w-full border p-2 rounded"
                  value={String(formData.cr || '')}
                  onChange={(e) => setFormData({ ...formData, cr: e.target.value })}
                />
                <input
                  type="number"
                  placeholder="No. of Courses"
                  className="w-full border p-2 rounded"
                  value={String(formData.courses || '')}
                  onChange={(e) => setFormData({ ...formData, courses: e.target.value })}
                />
              </div>
            </>
          )}

          {modalType === 'payments' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              {formData.student_reference ? (
                <input
                  placeholder="Reference"
                  className="w-full border p-2 rounded bg-gray-50 text-gray-600"
                  value={`Referred by: ${String(formData.student_reference)}`}
                  readOnly
                />
              ) : null}
              <input
                required
                placeholder="Semester (e.g. Spring 2024)"
                className="w-full border p-2 rounded"
                value={String(formData.semester || '')}
                onChange={(e) => setFormData({ ...formData, semester: e.target.value })}
              />
              <input
                required
                type="number"
                placeholder="Amount Paid"
                className="w-full border p-2 rounded font-bold text-lg"
                value={String(formData.amount || '')}
                onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
              />
              <input
                type="date"
                className="w-full border p-2 rounded"
                value={String(formData.date || '')}
                onChange={(e) => setFormData({ ...formData, date: e.target.value })}
              />
              <label className="block text-sm font-bold text-gray-700 mt-2 mb-1">Payment Through (Bank)</label>
              <select
                className="w-full border p-2 rounded bg-white"
                value={customBank ? '__other__' : String(formData.bank || '')}
                onChange={(e) => {
                  const v = e.target.value;
                  if (v === '__other__') {
                    setCustomBank(true);
                    setFormData({ ...formData, bank: '' });
                  } else {
                    setCustomBank(false);
                    setFormData({ ...formData, bank: v });
                  }
                }}
              >
                <option value="">Select Bank</option>
                <option value="Cash">Cash</option>
                {data.banks.map((b) => (
                  <option key={b.id} value={b.name}>
                    {b.name}
                  </option>
                ))}
                <option value="__other__">Other</option>
              </select>
              {customBank && (
                <input
                  required
                  autoFocus
                  placeholder="Enter reason / bank name"
                  className="w-full border p-2 rounded mt-2"
                  value={String(formData.bank || '')}
                  onChange={(e) => setFormData({ ...formData, bank: e.target.value })}
                />
              )}
            </>
          )}

          {modalType === 'loans' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              {formData.student_reference ? (
                <input
                  placeholder="Reference"
                  className="w-full border p-2 rounded bg-gray-50 text-gray-600"
                  value={`Referred by: ${String(formData.student_reference)}`}
                  readOnly
                />
              ) : null}
              <input
                required
                placeholder="Semester (e.g. Spring 2024)"
                className="w-full border p-2 rounded"
                value={String(formData.semester || '')}
                onChange={(e) => setFormData({ ...formData, semester: e.target.value })}
              />
              <input
                required
                type="number"
                placeholder="Loan Amount"
                className="w-full border p-2 rounded font-bold text-lg"
                value={String(formData.amount || '')}
                onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
              />
              <input
                type="date"
                className="w-full border p-2 rounded"
                value={String(formData.date || '')}
                onChange={(e) => setFormData({ ...formData, date: e.target.value })}
              />
              <div className="bg-purple-50 border border-purple-200 text-purple-800 text-xs p-2 rounded">
                This is recorded as a payment (source: <strong>Loan</strong>) and will reduce the student's
                outstanding balance for this semester on the Clearance report and Payments tab.
              </div>
            </>
          )}

          {modalType === 'others' && (
            <>
              <input
                placeholder="Registration No (leave blank for a Gap Fee applied to everyone not enrolled this term)"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              <div className="grid grid-cols-2 gap-4">
                <input
                  required
                  placeholder="Semester"
                  className="w-full border p-2 rounded"
                  value={String(formData.semester || '')}
                  onChange={(e) => setFormData({ ...formData, semester: e.target.value })}
                />
                <input
                  required
                  placeholder="Fee Head (e.g. Fine, Gap Fee)"
                  className="w-full border p-2 rounded"
                  value={String(formData.fee_name || '')}
                  onChange={(e) => setFormData({ ...formData, fee_name: e.target.value })}
                />
              </div>
              <input
                required
                type="number"
                placeholder="Amount"
                className="w-full border p-2 rounded font-bold text-lg"
                value={String(formData.amount || '')}
                onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
              />
              {norm(formData.fee_name).includes('gap') && (
                <div className="bg-orange-50 border border-orange-200 text-orange-800 text-xs p-2 rounded">
                  Fee Head contains "Gap": this will show up on the Clearance report for "
                  {String(formData.semester || '...')}" even though there's no enrollment record for that term —{' '}
                  {formData.reg_no ? (
                    <>
                      charged only to <strong>{String(formData.reg_no)}</strong>
                    </>
                  ) : (
                    <>
                      charged to <strong>every student</strong> with no enrollment that term
                    </>
                  )}
                  .
                </div>
              )}
            </>
          )}

          {modalType === 'discounts' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              <input
                required
                placeholder="Term"
                className="w-full border p-2 rounded"
                value={String(formData.term || '')}
                onChange={(e) => setFormData({ ...formData, term: e.target.value })}
              />
              <input
                required
                type="number"
                placeholder="Discount %"
                className="w-full border p-2 rounded"
                value={String(formData.discount || '')}
                onChange={(e) => setFormData({ ...formData, discount: e.target.value })}
              />
              <textarea
                placeholder="Description / Reason (optional)"
                rows={2}
                className="w-full border p-2 rounded"
                value={String(formData.description || '')}
                onChange={(e) => setFormData({ ...formData, description: e.target.value })}
              />
              <label className="block text-sm font-bold text-gray-700 mt-2 mb-1">Attachment (optional)</label>
              {formData.has_attachment && !formData.attachment && !formData.removeAttachment && (
                <div className="flex items-center justify-between bg-gray-50 border p-2 rounded mb-2 text-sm">
                  <button
                    type="button"
                    className="text-blue-600 underline truncate"
                    onClick={() => viewDiscountAttachment(editingId)}
                  >
                    View current: {String(formData.attachment_name || 'attachment')}
                  </button>
                  <button
                    type="button"
                    className="text-red-600 text-xs ml-2 flex-shrink-0"
                    onClick={() => setFormData({ ...formData, removeAttachment: true })}
                  >
                    Remove
                  </button>
                </div>
              )}
              {formData.removeAttachment ? (
                <div className="text-xs text-red-600 mb-2">Current attachment will be removed on save.</div>
              ) : formData.attachment ? (
                <div className="text-xs text-green-600 mb-2">New file selected: {String(formData.attachmentName || '')}</div>
              ) : null}
              <input
                type="file"
                accept="image/*,application/pdf"
                className="w-full border p-2 rounded bg-white text-sm"
                onChange={(e) => {
                  const file = e.target.files?.[0];
                  if (!file) return;
                  if (file.size > 5 * 1024 * 1024) {
                    alert('File is too large (max 5MB)');
                    e.target.value = '';
                    return;
                  }
                  const reader = new FileReader();
                  reader.onload = () => {
                    setFormData({
                      ...formData,
                      attachment: String(reader.result || ''),
                      attachmentName: file.name,
                      removeAttachment: false,
                    });
                  };
                  reader.readAsDataURL(file);
                }}
              />
            </>
          )}

          {modalType === 'banks' && (
            <>
              <input
                required
                placeholder="Bank Name"
                className="w-full border p-2 rounded"
                value={String(formData.name || '')}
                onChange={(e) => setFormData({ ...formData, name: e.target.value })}
              />
              <input
                placeholder="Account Number (Optional)"
                className="w-full border p-2 rounded"
                value={String(formData.account_no || '')}
                onChange={(e) => setFormData({ ...formData, account_no: e.target.value })}
              />
              <div className="grid grid-cols-2 gap-4">
                <input
                  placeholder="Branch (Optional)"
                  className="w-full border p-2 rounded"
                  value={String(formData.branch || '')}
                  onChange={(e) => setFormData({ ...formData, branch: e.target.value })}
                />
                <input
                  placeholder="Branch Code (Optional)"
                  className="w-full border p-2 rounded"
                  value={String(formData.branch_code || '')}
                  onChange={(e) => setFormData({ ...formData, branch_code: e.target.value })}
                />
              </div>
            </>
          )}

          {modalType === 'vouchers' && (
            <>
              <input
                required
                placeholder="Registration No"
                className="w-full border p-2 rounded"
                value={String(formData.reg_no || '')}
                onChange={handleRegChange}
              />
              <input
                placeholder="Student Name"
                className="w-full border p-2 rounded bg-gray-50 font-bold text-gray-700"
                value={String(formData.name || '')}
                readOnly
              />
              <input
                placeholder="Program"
                className="w-full border p-2 rounded"
                value={String(formData.program || '')}
                onChange={(e) => setFormData({ ...formData, program: e.target.value })}
              />
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <select
                    required
                    className="w-full border p-2 rounded bg-white"
                    value={customSem ? '__other__' : String(formData.sem || '')}
                    onChange={(e) => {
                      const v = e.target.value;
                      if (v === '__other__') {
                        setCustomSem(true);
                        setFormData({ ...formData, sem: '' });
                      } else {
                        setCustomSem(false);
                        setFormData({ ...formData, sem: v });
                      }
                    }}
                  >
                    <option value="">Select Sem</option>
                    {uniqueSessions.map((s) => (
                      <option key={s} value={s}>
                        {s}
                      </option>
                    ))}
                    <option value="__other__">Other</option>
                  </select>
                  {customSem && (
                    <input
                      required
                      autoFocus
                      placeholder="Sem (e.g. Spring 2024)"
                      className="w-full border p-2 rounded mt-2"
                      value={String(formData.sem || '')}
                      onChange={(e) => setFormData({ ...formData, sem: e.target.value })}
                    />
                  )}
                </div>
                <input
                  required
                  type="number"
                  placeholder="Amount"
                  className="w-full border p-2 rounded font-bold"
                  value={String(formData.amount || '')}
                  onChange={(e) => setFormData({ ...formData, amount: e.target.value })}
                />
              </div>
              <label className="block text-sm font-bold text-gray-700 mt-2 mb-1">Particulars</label>
              <select
                className="w-full border p-2 rounded bg-white"
                value={customParticular ? '__other__' : String(formData.particulars || '')}
                onChange={(e) => handleParticularChange(e.target.value)}
              >
                <option value="">Select Particular</option>
                {data.particulars.map((p) => (
                  <option key={p.id} value={p.name}>
                    {p.name}
                  </option>
                ))}
                <option value="__other__">Other</option>
              </select>
              {customParticular && (
                <input
                  autoFocus
                  placeholder="Particulars (e.g. Tuition Fee, Exam Fee)"
                  className="w-full border p-2 rounded mt-2"
                  value={String(formData.particulars || '')}
                  onChange={(e) => setFormData({ ...formData, particulars: e.target.value })}
                />
              )}
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-xs font-bold text-gray-500 uppercase mb-1">Date</label>
                  <input
                    type="date"
                    className="w-full border p-2 rounded"
                    value={String(formData.date || '')}
                    onChange={(e) => setFormData({ ...formData, date: e.target.value })}
                  />
                </div>
                <div>
                  <label className="block text-xs font-bold text-gray-500 uppercase mb-1">Due Date</label>
                  <input
                    type="date"
                    className="w-full border p-2 rounded"
                    value={String(formData.due_date || '')}
                    onChange={(e) => setFormData({ ...formData, due_date: e.target.value })}
                  />
                </div>
              </div>

              <label className="block text-sm font-bold text-gray-700 mt-2 mb-1">Bank</label>
              <select
                required
                className="w-full border p-2 rounded bg-white"
                value={String(formData.bank || '')}
                onChange={(e) => {
                  const b = data.banks.find((bank) => bank.name === e.target.value);
                  setFormData({
                    ...formData,
                    bank: e.target.value,
                    bank_account_no: b?.account_no || '',
                    bank_branch: b?.branch || '',
                    bank_branch_code: b?.branch_code || '',
                  });
                }}
              >
                <option value="">Select Bank</option>
                {data.banks.map((b) => (
                  <option key={b.id} value={b.name}>
                    {b.name}
                  </option>
                ))}
              </select>
              {formData.bank ? (
                <div className="text-xs text-gray-500">
                  {formData.bank_account_no ? <>A/C: {String(formData.bank_account_no)} </> : null}
                  {formData.bank_branch ? <>· Branch: {String(formData.bank_branch)} </> : null}
                  {formData.bank_branch_code ? <>· Code: {String(formData.bank_branch_code)}</> : null}
                </div>
              ) : null}

              <label className="block text-sm font-bold text-gray-700 mt-2 mb-1">Voucher / Challan No</label>
              <div className="flex gap-2 items-center">
                <input
                  placeholder="Prefix (e.g. SAP-F26)"
                  className="w-1/2 border p-2 rounded"
                  value={voucherPrefix}
                  onChange={(e) => setVoucherPrefix(e.target.value)}
                />
                <button
                  type="button"
                  disabled={voucherNumberBusy || !voucherPrefix.trim()}
                  onClick={() => generateVoucherNumber(voucherPrefix)}
                  className="px-3 py-2 bg-gray-100 rounded hover:bg-gray-200 font-bold text-sm whitespace-nowrap disabled:opacity-50"
                >
                  {voucherNumberBusy ? 'Generating...' : 'Generate No.'}
                </button>
              </div>
              <input
                required
                placeholder="Challan No"
                className="w-full border p-2 rounded font-mono bg-gray-50"
                value={String(formData.challan_no || '')}
                onChange={(e) => setFormData({ ...formData, challan_no: e.target.value })}
              />
            </>
          )}

          {modalType === 'users' && (
            <div className="space-y-4">
              <input
                required
                placeholder="Username"
                className="w-full border p-2 rounded"
                value={String(formData.username || '')}
                onChange={(e) => setFormData({ ...formData, username: e.target.value })}
              />
              <input
                required={!editingId}
                type="password"
                placeholder={editingId ? 'New Password (leave blank to keep current)' : 'Password'}
                className="w-full border p-2 rounded"
                value={String(formData.password || '')}
                onChange={(e) => setFormData({ ...formData, password: e.target.value })}
              />
              <select
                className="w-full border p-2 rounded bg-white"
                value={String(formData.role || 'user')}
                onChange={(e) => setFormData({ ...formData, role: e.target.value })}
              >
                <option value="user">Regular User</option>
                <option value="admin">Administrator</option>
              </select>
              {formData.role !== 'admin' && (
                <div className="bg-gray-50 p-3 rounded border">
                  <label className="block text-xs font-bold text-gray-500 mb-2 uppercase">Tab Access Permissions</label>
                  <div className="grid grid-cols-2 gap-2">
                    {TABS.map((t) => (
                      <label key={t.id} className="flex items-center gap-2 text-sm cursor-pointer">
                        <input
                          type="checkbox"
                          checked={((formData.permissions as string[]) || []).includes(t.id)}
                          onChange={() => togglePermission(t.id)}
                        />
                        {t.label}
                      </label>
                    ))}
                  </div>
                </div>
              )}
            </div>
          )}

          <div className="flex justify-end gap-3 mt-6">
            <button
              type="button"
              onClick={() => setShowModal(false)}
              className="px-4 py-2 bg-gray-100 rounded hover:bg-gray-200 font-bold"
            >
              Cancel
            </button>
            <button type="submit" className="px-6 py-2 bg-blue-600 text-white rounded hover:bg-blue-700 font-bold">
              Save Record
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
