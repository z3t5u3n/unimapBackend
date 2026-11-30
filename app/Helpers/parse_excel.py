#!/usr/bin/env python3
import sys
import json
import unicodedata

def normalize_key(key):
    if not key:
        return ""
    s = str(key).strip().lower()
    s = ''.join(c for c in unicodedata.normalize('NFD', s) if unicodedata.category(c) != 'Mn')
    s = s.replace(' ', '_').replace('-', '_').replace('.', '')
    return s

def parse_excel(file_path):
    try:
        import openpyxl
        wb = openpyxl.load_workbook(file_path, data_only=True)
        ws = wb.active
        
        rows = list(ws.iter_rows(values_only=True))
        if not rows:
            print(json.dumps([]))
            return

        raw_headers = rows[0]
        headers = [normalize_key(h) for h in raw_headers]

        result = []
        for row in rows[1:]:
            if not any(row):
                continue
            item = {}
            for h, val in zip(headers, row):
                if not h:
                    continue
                item[h] = str(val).strip() if val is not None else ""
            result.append(item)

        print(json.dumps(result, ensure_ascii=False))
    except Exception as e:
        sys.stderr.write(f"Error parsing excel: {str(e)}\n")
        sys.exit(1)

if __name__ == "__main__":
    if len(sys.argv) < 2:
        sys.stderr.write("Usage: python3 parse_excel.py <path_to_xlsx>\n")
        sys.exit(1)
    parse_excel(sys.argv[1])
