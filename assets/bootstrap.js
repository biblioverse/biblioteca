import { startStimulusApp } from '@symfony/stimulus-bundle';

// Registers the Stimulus controllers of controllers.json and of the controllers/ directory
export const app = startStimulusApp();
// register any custom, 3rd party controllers here
// app.register('some_controller_name', SomeImportedController);
