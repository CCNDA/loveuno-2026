# 產生 tests/fixtures/phone-variants.tsv：pip install phonenumbers==9.0.46 後 python tests/fixtures/phone-variants.py > tests/fixtures/phone-variants.tsv
# 欄位：國碼、地區、國際寫法（不含國碼）、會員可能打的寫法。寫法有：國際寫法、國內寫法、加國內字頭、前面多一個 0
import phonenumbers as p
from phonenumbers import PhoneNumberType as T, PhoneNumberFormat as F
print('# libphonenumber 9.0.46（python phonenumbers）的手機範例，由 tests/fixtures/phone-variants.py 產生；都是官方的示範號碼，不是真人的')
for cc, regs in sorted(p.COUNTRY_CODE_TO_REGION_CODE.items()):
    for r in regs:
        if r == '001': continue
        e = p.example_number_for_type(r, T.MOBILE)
        if not e: print(f'{cc}\t{r}\t\t'); continue
        nsn = p.national_significant_number(e); np = p.PhoneMetadata.metadata_for_region(r).national_prefix or ''
        nat = ''.join(c for c in p.format_number(e, F.NATIONAL) if c.isdigit())
        v = {nsn, '0' + nsn, np + nsn, '0' + np + nsn}
        if cc != 54: v |= {nat, '0' + nat}  # 阿根廷的國內寫法中間插一個 15，不收、畫面會說
        for x in sorted(v): print(f'{cc}\t{r}\t{nsn}\t{x}')
