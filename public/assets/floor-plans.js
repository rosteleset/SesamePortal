(() => {
  "use strict";
  const upload = document.querySelector('input[type="file"][name="image"][data-max-bytes]');
  upload?.addEventListener("change", () => {
    upload.setCustomValidity(upload.files[0]?.size > Number(upload.dataset.maxBytes) ? upload.dataset.limitMessage : "");
  });
  if (!window.L) return;
  const plans = JSON.parse(document.getElementById("fp-data")?.textContent || "[]");
  const ns = "http://www.w3.org/2000/svg";
  const imageUrl = plan => "/viewer/map/plan-image?id=" + encodeURIComponent(plan.id);
  const number = input => input?.value.trim() ? Number(input.value) : NaN;

  // Project once at a fixed Web Mercator zoom. Every map zoom uses the same alignment.
  function geometry(plan, anchors) {
    if (!anchors || anchors.some(p => !Object.values(p).every(Number.isFinite))) return null;
    const [a, b] = anchors;
    if (anchors.some(p => Math.abs(p.lat) > 85.051128 || Math.abs(p.lng) > 180)) return null;
    const project = (lat, lng) => L.CRS.EPSG3857.latLngToPoint(L.latLng(lat, lng), 20);
    const unproject = xy => L.CRS.EPSG3857.pointToLatLng(xy, 20);
    const near = lng => a.lng + ((lng - a.lng + 540) % 360 - 180);
    const origin = project(a.lat, a.lng);
    const delta = project(b.lat, near(b.lng)).subtract(origin);
    const dx = b.x - a.x, dy = b.y - a.y;
    const len = dx * dx + dy * dy;
    if (len < 1 || delta.distanceTo([0, 0]) < 0.001) return null;
    const u = (delta.x * dx + delta.y * dy) / len;
    const v = (delta.y * dx - delta.x * dy) / len;
    const pixel = (x, y) => origin.add([u * (x-a.x) - v * (y-a.y), v * (x-a.x) + u * (y-a.y)]);
    const bounds = L.bounds([pixel(0,0), pixel(plan.width,0), pixel(0,plan.height), pixel(plan.width,plan.height)]);
    const geoBounds = L.latLngBounds(unproject(bounds.min), unproject(bounds.max));
    const offset = pixel(0,0).subtract(bounds.min);
    return {
      bounds: geoBounds,
      // Inverse mapping is only for drawing saved geographic positions on the image.
      onImage(lat, lng) {
        const d = project(lat, near(lng)).subtract(origin);
        const scale = u*u + v*v;
        return {x:a.x + (u*d.x + v*d.y)/scale, y:a.y + (u*d.y - v*d.x)/scale};
      },
      overlay(opacity) {
        const svg = document.createElementNS(ns, "svg");
        const size = bounds.getSize();
        svg.setAttribute("viewBox", [0,0,size.x,size.y].join(" "));
        svg.setAttribute("preserveAspectRatio", "none");
        const image = document.createElementNS(ns, "image");
        image.setAttribute("width", plan.width);
        image.setAttribute("height", plan.height);
        image.setAttribute("href", imageUrl(plan));
        image.setAttribute("transform", "matrix(" + [u,v,-v,u,offset.x,offset.y].join(" ") + ")");
        svg.append(image);
        return L.svgOverlay(svg, geoBounds, {interactive:false, opacity, className:"fp-overlay"});
      }
    };
  }

  function showOnMap(map, cameraLayer, planMarkers) {
    const select = document.getElementById("fp-focus");
    if (!select) return;
    const layers = plans.flatMap(plan => {
      const geo = geometry(plan, plan.anchors);
      return geo ? [{plan, geo, layer:null}] : [];
    });
    function update() {
      const visible = [];
      const hidden = new Set();
      const sorted = layers.slice().sort((a,b) => Number(b.plan.id === select.value) - Number(a.plan.id === select.value));
      for (const entry of sorted) {
        const inView = map.getZoom() >= entry.plan.min_zoom && map.getBounds().intersects(entry.geo.bounds);
        const overlap = inView && visible.some(item => item.geo.bounds.overlaps(entry.geo.bounds));
        if (inView && !overlap) {
          visible.push(entry);
          entry.layer ||= entry.geo.overlay(1);
          if (!map.hasLayer(entry.layer)) entry.layer.addTo(map);
        } else {
          if (entry.layer && map.hasLayer(entry.layer)) map.removeLayer(entry.layer);
          if (overlap) hidden.add(entry.plan.id);
        }
      }
      for (const {id,marker} of planMarkers) {
        if (hidden.has(id) && cameraLayer.hasLayer(marker)) cameraLayer.removeLayer(marker);
        if (!hidden.has(id) && !cameraLayer.hasLayer(marker)) cameraLayer.addLayer(marker);
      }
    }
    select.addEventListener("change", () => {
      const selected = layers.find(entry => entry.plan.id === select.value);
      if (selected) {
        const zoom = Math.max(selected.plan.min_zoom, map.getBoundsZoom(selected.geo.bounds, false, [32,32]));
        map.setView(selected.geo.bounds.getCenter(), Math.min(24,zoom), {animate:false});
      }
      update();
    });
    map.on("moveend zoomend", update);
    update();
  }

  function paperMap(element, plan) {
    const bounds = L.latLngBounds([0,0], [plan.height,plan.width]);
    const map = L.map(element, {crs:L.CRS.Simple, minZoom:-8, maxZoom:5, zoomSnap:0.25, attributionControl:false});
    L.imageOverlay(imageUrl(plan), bounds).addTo(map);
    map.fitBounds(bounds);
    return map;
  }

  function pointIcon(key) {
    return L.divIcon({className:"fp-point fp-point-" + key, html:key.toUpperCase(), iconSize:[24,24], iconAnchor:[12,12]});
  }

  function paperClick(plan, event) {
    const x = event.latlng.lng, y = plan.height - event.latlng.lat;
    return x >= 0 && x <= plan.width && y >= 0 && y <= plan.height ? {x,y} : null;
  }

  function editor(addBase, center, defaultZoom) {
    const form = document.getElementById("fp-calibrate");
    if (!form) return;
    const plan = plans[0], fields = form.elements;
    const paper = paperMap(document.getElementById("fp-paper"), plan);
    const container = document.getElementById("fp-geo");
    const start = center();
    const map = L.map(container,{maxZoom:24}).setView([start.lat,start.lng],defaultZoom());
    void addBase(map, container);
    const paperMarks = L.layerGroup().addTo(paper);
    const mapMarks = L.layerGroup().addTo(map);
    let preview;
    function draw() {
      paperMarks.clearLayers();
      mapMarks.clearLayers();
      if (preview) { map.removeLayer(preview); preview = null; }
      const anchors = ["a","b"].map(key => {
        const p = Object.fromEntries(["x","y","lat","lng"].map(axis => [axis, number(fields[key + "_" + axis])]));
        if (Number.isFinite(p.x) && Number.isFinite(p.y)) L.marker([plan.height-p.y,p.x], {icon:pointIcon(key), interactive:false}).addTo(paperMarks);
        if (Number.isFinite(p.lat) && Number.isFinite(p.lng) && Math.abs(p.lat)<=85.051128 && Math.abs(p.lng)<=180) {
          L.marker([p.lat,p.lng], {icon:pointIcon(key), interactive:false}).addTo(mapMarks);
        }
        return p;
      });
      const geo = geometry(plan, anchors);
      if (geo) preview = geo.overlay(0.55).addTo(map);
      form.querySelector("button").disabled = !geo;
      return geo;
    }
    const selected = () => fields.point.value;
    paper.on("click", event => {
      const p = paperClick(plan, event);
      if (!p) return;
      fields[selected()+"_x"].value = p.x.toFixed(3);
      fields[selected()+"_y"].value = p.y.toFixed(3);
      draw();
    });
    map.on("click", event => {
      fields[selected()+"_lat"].value = event.latlng.lat.toFixed(8);
      fields[selected()+"_lng"].value = event.latlng.wrap().lng.toFixed(8);
      draw();
    });
    for (const input of form.querySelectorAll('input[name$="_lat"],input[name$="_lng"]')) {
      input.addEventListener("input", draw);
      input.addEventListener("change", () => {
        const prefix = input.name.split("_")[0];
        const lat = number(fields[prefix+"_lat"]), lng = number(fields[prefix+"_lng"]);
        if (Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat)<=85.051128 && Math.abs(lng)<=180 &&
            !map.getBounds().contains([lat,lng])) map.setView([lat,lng],Math.max(map.getZoom(),18));
      });
    }
    const geo = draw();
    if (geo) map.fitBounds(geo.bounds,{padding:[22,22],maxZoom:24});
    const placement = document.getElementById("fp-place");
    if (placement && geo) placementEditor(plan, geo, placement);
  }

  function placementEditor(plan, geo, form) {
    const paper = paperMap(document.getElementById("fp-camera-map"), plan);
    const select = form.elements.camera;
    const marks = L.layerGroup().addTo(paper);
    let pending = null;
    function draw() {
      marks.clearLayers();
      for (const option of select.options) {
        const selected = option.selected;
        const placed = option.dataset.lat && option.dataset.lng;
        const p = (selected && pending) || (placed ? geo.onImage(Number(option.dataset.lat), Number(option.dataset.lng)) : null);
        if (!p) continue;
        const label = document.createElement("span");
        label.textContent = option.dataset.name;
        const marker = L.circleMarker([plan.height-p.y,p.x], {bubblingMouseEvents:false, radius:selected ? 8 : 5, color:selected ? "#a73713" : "#006876", fillOpacity:1})
          .addTo(marks).bindTooltip(label);
        marker.on("click", () => { select.value=option.value; pending=null; draw(); });
      }
      form.elements.x.value = pending?.x ?? "";
      form.elements.y.value = pending?.y ?? "";
      form.querySelector('[value="place"]').disabled = !select.value || !pending;
      form.querySelector('[value="unplace"]').disabled = !select.value || !select.selectedOptions[0]?.hasAttribute("data-lat");
    }
    select.addEventListener("change", () => {pending=null; draw();});
    paper.on("click", event => {
      if (!select.value) return;
      const p = paperClick(plan, event);
      if (p) {pending=p; draw();}
    });
    draw();
  }

  window.SesameFloorPlans = {editor, showOnMap};
})();
