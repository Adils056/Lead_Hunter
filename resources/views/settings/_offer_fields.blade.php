<div class="row g-2">
    <div class="col-md-4"><label class="form-label small">Name</label><input name="label" value="{{ old('label', $o?->label) }}" class="form-control form-control-sm" placeholder="Monthly bookkeeping" required></div>
    <div class="col-md-8"><label class="form-label small">One sentence: "We help businesses like yours with ..."</label>
        <input name="pitch" value="{{ old('pitch', $o?->pitch) }}" class="form-control form-control-sm" placeholder="keeping accounts up to date so tax time is calm" required maxlength="220"></div>
    <div class="col-md-12"><label class="form-label small">Which kinds of business does it fit? <span class="text-muted">(comma separated; empty = every kind)</span></label>
        <input name="industries" value="{{ old('industries', $o ? implode(', ', (array) $o->industries) : '') }}" class="form-control form-control-sm" placeholder="restaurant, cafe, salon"></div>
    <div class="col-md-12 small">Also relevant when:
        @foreach($signals as $k => $label)
            <label class="ms-2"><input type="checkbox" name="triggers[]" value="{{ $k }}" @checked(in_array($k, old('triggers', (array) $o?->triggers), true))> {{ $label }}</label>
        @endforeach
    </div>
</div>
