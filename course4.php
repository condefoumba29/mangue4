<?php require_once __DIR__ . '/auth_guard.php'; ?>

<form action="enregistrer.php" method="post">
  <label for="compte">Compte comptable</label>
  <select id="compte" name="compte" required>
    <option value="">-- Choisir un compte --</option>
    <option value="401000" data-intitule="Fournisseurs">401000 - Fournisseurs</option>
    <option value="411000" data-intitule="Clients">411000 - Clients</option>
    <option value="512000" data-intitule="Banque">512000 - Banque</option>
    <option value="606000" data-intitule="Achats non stockés">606000 - Achats non stockés</option>
  </select>

  <label for="intitule">Intitulé comptable</label>
  <input type="text" id="intitule" name="intitule" readonly>

  <button type="submit">Enregistrer</button>
</form>

<script>
  const compte = document.getElementById("compte");
  const intitule = document.getElementById("intitule");

  compte.addEventListener("change", function () {
    const option = this.options[this.selectedIndex];
    intitule.value = option.dataset.intitule || "";
  });
</script>