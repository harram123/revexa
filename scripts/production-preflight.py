"""Read-only local release checks; never reads .env or connects to a database."""
import json, sys
from pathlib import Path
root=Path(__file__).resolve().parents[1]
build=root/'public/build'
errors=[]
try:
    manifest=json.loads((build/'manifest.json').read_text())
    if 'resources/js/main.jsx' not in manifest: errors.append('Missing main entry')
    for key,entry in manifest.items():
        for dep in entry.get('imports',[])+entry.get('dynamicImports',[]):
            if dep not in manifest: errors.append('Missing manifest dependency: '+dep)
        for name in ([entry['file']] if 'file' in entry else [])+entry.get('css',[])+entry.get('assets',[]):
            path=build/name
            if not path.resolve().is_relative_to(build.resolve()) or not path.is_file(): errors.append('Missing/unsafe asset: '+name)
except (OSError,ValueError,TypeError) as e: errors.append('Invalid or missing manifest')
if (root/'public/hot').exists(): errors.append('public/hot exists: back up and remove on production only')
for error in errors: print('FAIL:',error)
print('Local release checks:', 'FAIL' if errors else 'PASS')
sys.exit(bool(errors))
