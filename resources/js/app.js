// resources/js/app.js
import Alpine from "alpinejs";
import Collapse from "@alpinejs/collapse";
import registerSalesPage from "./pages/sales";
import registerRecipeBoardPage from "./pages/recipe-board";
import registerStockCountsPage from "./pages/stock-counts";
import registerKitchenMonitor from "./pages/kitchen-monitor";
import registerKitchenExpo from "./pages/kitchen-expo";
import registerKitchenService from "./pages/kitchen-service";
import registerFilterLoading from "./loading";
import registerNavigation from "./navigation";
import { fitKpiValues, glideNavIndicator, playCardEntrance, playCountUp } from "./theme";   // also sets window.gfsTheme
 
window.Alpine = Alpine;
 
Alpine.plugin(Collapse);
 
// import halaman
registerSalesPage(Alpine);
registerRecipeBoardPage(Alpine);
registerStockCountsPage(Alpine);
registerKitchenMonitor(Alpine);   // Live Kitchen Monitor: polls the portal's own database only
registerKitchenExpo(Alpine);      // Expo Display (Phase 6A): derived from station progress, portal database only
registerKitchenService(Alpine);   // Pass collection and runner (Phase 6B): portal service records only
registerNavigation(Alpine);   // sidebar layouts, menu button, appearance panel
 
Alpine.start();

registerFilterLoading(Alpine);   // blurred loading overlay on every filter reload

// Theme motion runs once Alpine has shown/hidden its elements.
requestAnimationFrame(() => {
    fitKpiValues();      // before the count-up measures the final width
    glideNavIndicator();
    playCardEntrance();
    playCountUp();
});
 