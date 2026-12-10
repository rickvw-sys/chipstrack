/* Chipstrack: verbinding met de eigen server (server/api.php).
   Vervangt supabase-js. Werkt op dezelfde manier (SB.from(...).select(...), SB.rpc(...), SB.auth..., SB.storage...),
   zodat de rest van de app bijna niet hoeft te veranderen. */
(function () {
  var TK = "ct_auth", TU = "ct_user";
  function get(k) { try { return localStorage.getItem(k) || ""; } catch (e) { return ""; } }
  function set(k, v) { try { if (v) localStorage.setItem(k, v); else localStorage.removeItem(k); } catch (e) {} }

  function createClient(apiUrl) {
    var listeners = [];
    function emit(ev, s) { listeners.forEach(function (cb) { try { cb(ev, s); } catch (e) {} }); }
    function storeSession(s) {
      set(TK, s && s.access_token || "");
      set(TU, s && s.user ? JSON.stringify(s.user) : "");
    }
    function storedSession() {
      var t = get(TK), u = null;
      if (!t) return null;
      try { u = JSON.parse(get(TU) || "null"); } catch (e) {}
      return u ? { access_token: t, refresh_token: t, user: u } : null;
    }

    async function call(body, form) {
      var h = {}, t = get(TK), opt = { method: "POST", headers: h, credentials: "same-origin", cache: "no-store" };
      if (t) h["X-Auth-Token"] = t;
      if (form) opt.body = form; else { h["Content-Type"] = "application/json"; opt.body = JSON.stringify(body); }
      var res, j = null;
      try { res = await fetch(apiUrl, opt); } catch (e) { return { data: null, error: { message: "Failed to fetch" }, net: true }; }
      try { j = await res.json(); } catch (e) {}
      if (!j) return { data: null, error: { message: "Serverfout (" + res.status + ")" } };
      if (res.status === 401 && t && !(body && body.op === "auth")) { storeSession(null); emit("SIGNED_OUT", null); }
      if (j.error) return { data: null, error: j.error, status: res.status };
      return { data: j.data === undefined ? null : j.data, error: null, status: res.status };
    }

    /* ---------- tabellen ---------- */
    function Query(table) { this.t = table; this.a = "select"; this.cols = "*"; this.f = []; this.o = null; this.l = null; this.v = null; this.ret = null; this.one = false; }
    Query.prototype.select = function (c) { if (this.a === "select") this.cols = c || "*"; else this.ret = c || "*"; return this; };
    Query.prototype.insert = function (v) { this.a = "insert"; this.v = v; return this; };
    Query.prototype.update = function (v) { this.a = "update"; this.v = v; return this; };
    Query.prototype["delete"] = function () { this.a = "delete"; return this; };
    Query.prototype.eq = function (c, v) { this.f.push([c, "eq", v]); return this; };
    Query.prototype["in"] = function (c, v) { this.f.push([c, "in", v]); return this; };
    Query.prototype.order = function (c, o) { this.o = { column: c, ascending: !(o && o.ascending === false) }; return this; };
    Query.prototype.limit = function (n) { this.l = n; return this; };
    Query.prototype.single = function () { this.one = true; return this; };
    Query.prototype.run = async function () {
      var r = await call({ op: "query", table: this.t, action: this.a, columns: this.cols, filters: this.f, order: this.o, limit: this.l, values: this.v, returning: this.ret });
      if (!r.error && this.one) {
        if (!Array.isArray(r.data) || r.data.length !== 1) return { data: null, error: { message: "JSON object requested, multiple (or no) rows returned" } };
        r.data = r.data[0];
      }
      return { data: r.data, error: r.error };
    };
    Query.prototype.then = function (ok, bad) { return this.run().then(ok, bad); };

    /* ---------- foto's ---------- */
    function bucket() {
      return {
        upload: async function (path, blob) {
          var fd = new FormData();
          fd.append("path", path);
          fd.append("file", blob, path.split("/").pop());
          var r = await call(null, fd);
          return { data: r.error ? null : { path: path }, error: r.error };
        },
        getPublicUrl: function (path) { return { data: { publicUrl: "/photos/" + path } }; },
        list: async function (prefix) { var r = await call({ op: "storage", action: "list", prefix: prefix }); return { data: r.data || [], error: r.error }; },
        remove: async function (paths) { var r = await call({ op: "storage", action: "remove", paths: paths }); return { data: r.data, error: r.error }; }
      };
    }

    /* ---------- inloggen ---------- */
    // Link uit de mail "wachtwoord vergeten": #type=recovery&rt=<code>  ->  eenmalig inloggen, daarna nieuw wachtwoord kiezen
    var pending = null, m = /[#&]type=recovery&rt=([0-9a-f]{48})/.exec(location.hash);
    if (m) {
      pending = call({ op: "auth", action: "recover", token: m[1] }).then(function (r) {
        try { history.replaceState(null, "", location.pathname + location.search); } catch (e) {}
        if (r.data && r.data.session) { storeSession(r.data.session); setTimeout(function () { emit("PASSWORD_RECOVERY", r.data.session); }, 0); }
      });
    }

    var auth = {
      onAuthStateChange: function (cb) { listeners.push(cb); return { data: { subscription: { unsubscribe: function () { listeners = listeners.filter(function (x) { return x !== cb; }); } } } }; },
      getSession: async function () {
        if (pending) { await pending; pending = null; }
        var s = storedSession();
        if (!s) return { data: { session: null }, error: null };
        var r = await call({ op: "auth", action: "session" });
        if (r.net) return { data: { session: s }, error: null };          // geen internet: blijf ingelogd
        if (r.data && r.data.user) { s.user = r.data.user; storeSession(s); return { data: { session: s }, error: null }; }
        storeSession(null);
        return { data: { session: null }, error: null };
      },
      setSession: async function (tokens) {
        set(TK, tokens && tokens.access_token || "");
        var r = await call({ op: "auth", action: "session" });
        if (r.data && r.data.user) { var s = { access_token: tokens.access_token, refresh_token: tokens.access_token, user: r.data.user }; storeSession(s); emit("SIGNED_IN", s); return { data: { user: r.data.user, session: s }, error: null }; }
        storeSession(null);
        return { data: { user: null, session: null }, error: r.error || { message: "Ongeldige sessie" } };
      },
      signUp: async function (o) {
        var d = (o.options && o.options.data) || {};
        var r = await call({ op: "auth", action: "signup", email: o.email, password: o.password, username: d.username, country: d.country });
        if (r.error) return { data: { user: null, session: null }, error: r.error };
        if (r.data.session) { storeSession(r.data.session); emit("SIGNED_IN", r.data.session); }
        return { data: { user: r.data.user, session: r.data.session }, error: null };
      },
      updateUser: async function (o) {
        var r = await call({ op: "auth", action: "update_password", password: o.password });
        return { data: { user: r.data && r.data.user }, error: r.error };
      },
      signOut: async function () {
        try { await call({ op: "auth", action: "logout" }); } catch (e) {}
        storeSession(null);
        emit("SIGNED_OUT", null);
        return { error: null };
      }
    };

    return {
      from: function (t) { return new Query(t); },
      rpc: async function (fn, args) { var r = await call({ op: "rpc", fn: fn, args: args || {} }); return { data: r.data, error: r.error }; },
      storage: { from: bucket },
      auth: auth,
      // inloggen met gebruikersnaam of e-mail, en "wachtwoord vergeten" (vervangt de Supabase-functie "login")
      authFn: async function (body) {
        var r = await call(Object.assign({ op: "auth" }, body));
        if (r.net) return { error: "net" };
        if (r.status === 429) return { error: "rate" };
        var d = r.data || {};
        if (d.session || d.ok) return d;
        return { error: d.error || (r.error ? "net" : "invalid") };
      }
    };
  }
  window.ChipsDB = { createClient: createClient };
})();
